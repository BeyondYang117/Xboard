<?php

namespace App\Observers;

use App\Models\Plan;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\TrafficResetService;

class PlanObserver
{
    public function created(Plan $plan): void
    {
        // The database supplies sell when it is omitted on insert.
        if ($plan->show && ($listed = $plan->fresh()) && $listed->isPubliclyListed()) {
            HookManager::call('plan.listed', $listed);
        }
    }

    /**
     * reset user  next_reset_at
     */
    public function updated(Plan $plan): void
    {
        if ($plan->wasChanged(['show', 'sell', 'prices']) && $plan->isPubliclyListed()) {
            $previous = (new Plan)->setRawAttributes($plan->getRawOriginal());
            if (!$previous->isPubliclyListed()) {
                HookManager::call('plan.listed', $plan);
            }
        }

        if (!$plan->isDirty('reset_traffic_method')) {
            return;
        }
        $trafficResetService = app(TrafficResetService::class);
        User::where('plan_id', $plan->id)
            ->where('banned', 0)
            ->where(function ($query) {
                $query->where('expired_at', '>', time())
                    ->orWhereNull('expired_at');
            })
            ->lazyById(500)
            ->each(function (User $user) use ($trafficResetService) {
                $nextResetTime = $trafficResetService->calculateNextResetTime($user);
                $user->update([
                    'next_reset_at' => $nextResetTime?->timestamp,
                ]);
            });
    }
}

