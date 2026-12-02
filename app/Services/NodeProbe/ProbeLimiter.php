<?php

namespace App\Services\NodeProbe;

use Illuminate\Support\Facades\Cache;

class ProbeLimiter
{
    public function run(int $nodeId, callable $test): array
    {
        $node = Cache::lock("node-probe:running:{$nodeId}", 25);
        if (!$node->get()) {
            return ['state' => 'busy', 'message' => '此节点正在测试，请稍后重试'];
        }
        try {
            for ($i = 0; $i < 4; $i++) {
                $slot = Cache::lock("node-probe:slot:{$i}", 25);
                if ($slot->get()) {
                    try {
                        return $test();
                    } finally {
                        $slot->release();
                    }
                }
            }
            return ['state' => 'busy', 'message' => '测试任务较多，请稍后重试'];
        } finally {
            $node->release();
        }
    }
}
