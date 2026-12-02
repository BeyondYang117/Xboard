<?php

namespace App\Console\Commands;

use App\Models\Plugin;
use App\Services\TelegramNodeStatusService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class TelegramNodeStatus extends Command
{
    protected $signature = 'telegram:node-status';
    protected $description = '同步 Telegram 群置顶的节点状态';

    public function handle(TelegramNodeStatusService $service): int
    {
        $plugin = Plugin::where('code', 'telegram')->where('is_enabled', true)->first();
        $config = json_decode($plugin?->config ?? '{}', true) ?: [];
        $chat = trim((string) ($config['node_status_chat_id'] ?? ''));
        $token = admin_setting('telegram_bot_token');
        if (!$chat || !$token || !admin_setting('telegram_bot_enable', false)) {
            return self::SUCCESS;
        }
        $chatId = filter_var($chat, FILTER_VALIDATE_INT);
        if (!$chatId || $chatId >= 0) {
            $this->error('节点状态群 ID 必须是负整数。');
            return self::FAILURE;
        }
        $start = TelegramNodeStatusService::startHour($config);
        if (now('Asia/Shanghai')->hour < $start) {
            return self::SUCCESS;
        }
        // The bot ID survives token rotation. Each bot and group owns its own message.
        $destination = explode(':', $token, 2)[0] . '/' . $chatId;
        Cache::lock('telegram:node-status:' . hash('sha256', $destination), 3600)->get(
            fn () => $service->sync($chatId, $destination, (int) ($config['node_status_user_id'] ?? 0), $start)
        );
        return self::SUCCESS;
    }
}
