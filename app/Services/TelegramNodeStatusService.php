<?php

namespace App\Services;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeProbe\NodeProbe;
use App\Services\NodeProbe\ProbeLimiter;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class TelegramNodeStatusService
{
    public function __construct(
        private NodeProbe $probe,
        private ProbeLimiter $limiter,
        private TelegramService $telegram,
    ) {}

    public static function startHour(array $config): int
    {
        return filter_var($config['node_status_start_hour'] ?? 8, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 23],
        ]) ?: 8;
    }

    public function sync(int $chatId, string $destination, int $userId, int $startHour): void
    {
        $started = now('Asia/Shanghai');
        $rows = $this->checkNodes($userId ? User::find($userId) : null, $started->copy()->startOfHour()->addMinutes(55));
        $at = now('Asia/Shanghai');
        if (!$at->isSameHour($started)) {
            return;
        }
        $next = $started->hour === 23
            ? sprintf('明天 %02d:00', $startHour)
            : sprintf('%02d:00', $started->hour + 1);
        $stamp = $at->format('Y-m-d H:i') . ' 北京时间';
        $lines = $this->statusLines($rows);
        $record = DB::table('v2_telegram_node_status')->where('destination', $destination);
        $record->insertOrIgnore(['destination' => $destination]);
        $saved = $record->first();
        $this->updatePin($chatId, $this->summary($lines, $stamp, $next), $record, $saved);
        $this->notifyChanges($chatId, $lines, $stamp, $record, json_decode($saved->reported_failures ?? '[]', true));
    }

    private function checkNodes(?User $user, \DateTimeInterface $deadline): array
    {
        $nodes = Server::where('show', true)->with('subscription')
            ->where(fn ($query) => $query->whereNull('transfer_enable')->orWhere('transfer_enable', 0)
                ->orWhereRaw('u + d < transfer_enable'))
            ->orderBy('sort')->orderBy('id')->get();
        $rows = [];
        foreach ($nodes as $node) {
            $subscription = $node->subscription;
            if ($node->subscription_id && (!$subscription || !$subscription->isAvailable())) {
                continue;
            }
            // An upstream probe cannot establish whether the subscriber's relay works.
            $state = 'unknown';
            if ($subscription?->delivery_mode !== 'relay' && now()->lt($deadline)) {
                $state = $this->test($node, $user, 'cloudflare');
                if ($state === 'failed') {
                    $state = $this->test($node, $user, 'google');
                }
            }
            $name = trim(preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $node->name));
            $name = mb_strimwidth($name ?: "节点 #{$node->id}", 0, 96, '…');
            $region = NodeClassification::region($node)['code'];
            $rows[$node->id] = compact('name', 'region', 'state');
        }
        return $rows;
    }

    private function statusLines(array $rows): array
    {
        $alternatives = [];
        foreach ($rows as $row) {
            if ($row['state'] === 'ok' && $row['region'] !== 'ZZ') {
                $alternatives[$row['region']] ??= $row['name'];
            }
        }
        $lines = ['failed' => [], 'unknown' => [], 'ok' => []];
        foreach ($rows as $id => $row) {
            ['name' => $name, 'region' => $region, 'state' => $state] = $row;
            $line = $name;
            if ($state === 'failed' && isset($alternatives[$region])) {
                $line .= "（同地区可用：{$alternatives[$region]}）";
            }
            $lines[$state][$id] = $line;
        }
        return $lines;
    }

    private function summary(array $lines, string $stamp, string $next): string
    {
        $counts = array_map('count', $lines);
        $text = "节点状态 · 面板代理实测\n{$stamp} · 下次检测 {$next}\n"
            . "可用 {$counts['ok']} · 故障 {$counts['failed']} · 未检测 {$counts['unknown']}";
        $listed = 0;
        $labels = ['failed' => '故障', 'unknown' => '未检测', 'ok' => '可用'];
        foreach ($lines as $state => $group) {
            foreach ($group as $name) {
                $line = "{$labels[$state]} · {$name}";
                // Reserve room for the omitted count and stay below Telegram's text limit.
                if (mb_strlen($text . $line, 'UTF-8') > 3900) {
                    break 2;
                }
                $text .= "\n{$line}";
                ++$listed;
            }
        }
        $omitted = array_sum($counts) - $listed;
        if ($omitted > 0) {
            $text .= "\n另有 {$omitted} 个节点未展开";
        }
        return $text;
    }

    private function updatePin(int $chatId, string $text, Builder $record, object $saved): void
    {
        $messageId = $saved->message_id;
        $pinned = $saved->pinned;
        if (!$messageId || !$this->telegram->editStatusMessage($chatId, $messageId, $text)) {
            $messageId = $this->telegram->createStatusMessage($chatId, $text);
            $pinned = false;
            $record->update(['message_id' => $messageId, 'pinned' => false]);
        }
        if (!$pinned) {
            $this->telegram->pinStatusMessage($chatId, $messageId);
            $record->update(['pinned' => true]);
        }
    }

    private function notifyChanges(int $chatId, array $lines, string $stamp, Builder $record, array $previous): void
    {
        $reported = array_intersect_key($previous, $lines['failed'] + $lines['unknown'] + $lines['ok']);
        $changes = [];
        foreach (array_diff_key($lines['failed'], $reported) as $id => $name) {
            $changes[$id] = '故障 · ' . $name;
        }
        foreach (array_intersect_key($lines['ok'], $reported) as $id => $name) {
            $changes[$id] = '恢复 · ' . $name;
        }
        foreach (array_chunk($changes, 15, true) as $batch) {
            $this->telegram->sendMessage($chatId, "节点状态变更 · {$stamp}\n" . implode("\n", $batch));
            foreach ($batch as $id => $line) {
                if (isset($lines['failed'][$id])) {
                    $reported[$id] = true;
                } else {
                    unset($reported[$id]);
                }
            }
            $record->update(['reported_failures' => json_encode($reported)]);
        }
        if (!$changes && $reported !== $previous) {
            $record->update(['reported_failures' => json_encode($reported)]);
        }
    }

    private function test(Server $node, ?User $user, string $target): string
    {
        $result = $this->limiter->run($node->id, fn () => $this->probe->probe($node, 'proxy', $target, $user));
        return in_array($result['state'], ['failed', 'ok'], true) ? $result['state'] : 'unknown';
    }
}
