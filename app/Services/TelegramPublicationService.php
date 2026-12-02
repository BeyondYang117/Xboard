<?php

namespace App\Services;

use App\Jobs\SendTelegramPublicationJob;
use App\Models\Notice;
use App\Models\Plan;
use App\Models\Plugin;
use Illuminate\Support\Facades\DB;

class TelegramPublicationService
{
    private function chat(array $config, string $kind): ?int
    {
        if (!filter_var($config["enable_{$kind}_publication"] ?? true, FILTER_VALIDATE_BOOLEAN)
            || !admin_setting('telegram_bot_enable', false) || !admin_setting('telegram_bot_token')) {
            return null;
        }
        $chat = trim((string) ($config['publication_chat_id'] ?? ''));
        $id = filter_var($chat !== '' ? $chat : ($config['node_status_chat_id'] ?? ''), FILTER_VALIDATE_INT);
        return $id !== false && $id < 0 ? $id : null;
    }

    public function queue(Notice|Plan $item, array $config, bool $updated = false): void
    {
        $kind = $item instanceof Notice ? 'notice' : 'plan';
        if (!$chat = $this->chat($config, $kind)) {
            return;
        }
        $job = new SendTelegramPublicationJob($kind, $item->id, $chat, $updated,
            $item instanceof Notice ? $this->noticeRevision($item) : null);
        DB::afterCommit(static function () use ($job) {
            try {
                dispatch($job);
            } catch (\Throwable $e) {
                // The publication has already succeeded even if the queue is unavailable.
                report($e);
            }
        });
    }

    private function noticeRevision(Notice $notice): string
    {
        return hash('sha256', serialize([$notice->title, $notice->content, $notice->img_url, $notice->tags]));
    }

    public function send(SendTelegramPublicationJob $job): void
    {
        $plugin = Plugin::where('code', 'telegram')->where('is_enabled', true)->first();
        if (!$plugin || $this->chat(json_decode($plugin->config ?? '{}', true) ?: [], $job->kind) !== $job->chatId) {
            return;
        }
        if ($job->kind === 'notice') {
            $notice = Notice::find($job->itemId);
            if (!$notice?->show || $job->revision !== $this->noticeRevision($notice)) {
                return;
            }
            $heading = $job->updated ? '公告更新' : '新公告';
            $text = "{$heading}｜{$notice->title}\n\n" . $this->plainText($notice->content);
            if ($notice->img_url) {
                $text .= "\n图片：" . $notice->img_url;
            }
            $tags = array_filter($notice->tags ?? [], 'is_string');
            if ($tags) {
                $text .= "\n标签：" . implode('、', $tags);
            }
        } else {
            $plan = Plan::find($job->itemId);
            if (!$plan?->isPubliclyListed() || !app(PlanService::class)->hasCapacity($plan)) {
                return;
            }
            $text = "套餐上架｜{$plan->name}\n流量：{$plan->transfer_enable} GB";
            $periods = Plan::getAvailablePeriods();
            $symbol = admin_setting('currency_symbol', '¥');
            foreach ($plan->subscriptionPrices() as $period => $price) {
                $text .= "\n" . $periods[$period]['name'] . '：' . $symbol . number_format($price, 2, '.', '');
            }
        }
        $site = trim((string) admin_setting('app_url', ''));
        $footer = $this->webUrl($site) && strlen($site) <= 512 ? "\n\n前往网站：" . $site : '';
        // Budget in UTF-16 units so astral characters cannot overflow a Telegram message.
        $body = mb_convert_encoding(trim($text), 'UTF-16LE', 'UTF-8');
        $budget = 8192 - strlen(mb_convert_encoding($footer, 'UTF-16LE', 'UTF-8'));
        $text = strlen($body) > $budget
            ? mb_convert_encoding(mb_strcut($body, 0, $budget - 2, 'UTF-16LE'), 'UTF-8', 'UTF-16LE') . '…'
            : trim($text);
        app(TelegramService::class)->sendMessage($job->chatId, $text . $footer);
    }

    private function webUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    private function plainText(string $html): string
    {
        $doc = new \DOMDocument();
        $doc->loadHTML('<meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($doc);
        foreach ($xpath->query('//script|//style') as $node) {
            $node->parentNode->removeChild($node);
        }
        foreach ($xpath->query('//a[@href]') as $link) {
            $url = trim($link->getAttribute('href'));
            if ($this->webUrl($url) && trim($link->textContent) !== $url) {
                $link->appendChild($doc->createTextNode(" ({$url})"));
            }
        }
        foreach ($xpath->query('//br|//p|//div|//li|//h1|//h2|//h3|//tr') as $block) {
            $block->appendChild($doc->createTextNode("\n"));
        }
        return trim($doc->textContent);
    }
}
