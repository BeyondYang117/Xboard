<?php

namespace App\Observers;

use App\Models\Notice;
use App\Services\Plugin\HookManager;

class NoticeObserver
{
    public function created(Notice $notice): void
    {
        if ($notice->show) {
            HookManager::call('notice.published', [$notice, false]);
        }
    }

    public function updated(Notice $notice): void
    {
        if ($notice->show && $notice->wasChanged(['show', 'title', 'content', 'img_url', 'tags'])) {
            HookManager::call('notice.published', [$notice, !$notice->wasChanged('show')]);
        }
    }
}
