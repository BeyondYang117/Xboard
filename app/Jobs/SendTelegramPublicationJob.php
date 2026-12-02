<?php

namespace App\Jobs;

use App\Exceptions\TelegramApiException;
use App\Services\TelegramPublicationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendTelegramPublicationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;
    public $timeout = 30;
    public $backoff = [10, 30, 60];

    public function __construct(public string $kind, public int $itemId, public int $chatId,
        public bool $updated, public ?string $revision)
    {
        $this->onQueue('send_telegram');
    }

    public function handle(TelegramPublicationService $service): void
    {
        try {
            $service->send($this);
        } catch (TelegramApiException $e) {
            if (!$e->isRetryable()) {
                $this->fail($e);
            } elseif ($e->retryAfter !== null) {
                $this->release(max(1, $e->retryAfter));
            } else {
                throw $e;
            }
        }
    }
}
