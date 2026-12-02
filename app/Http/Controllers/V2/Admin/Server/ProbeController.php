<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\User;
use App\Services\NodeProbe\NodeProbe;
use App\Services\NodeProbe\ProbeLimiter;
use App\Services\NodeProbe\ProbeResults;
use App\Services\NodeProbe\ProxyRunner;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProbeController extends Controller
{
    public function history(Request $request, ProxyRunner $runner)
    {
        $params = $request->validate(['ids' => 'required|array|max:200', 'ids.*' => 'integer|distinct']);
        $results = Server::whereIn('id', $params['ids'])->get()->mapWithKeys(fn ($node) => [$node->id => [
            'tcp' => ProbeResults::get($node, 'tcp'), 'proxy' => ProbeResults::get($node, 'proxy'),
        ]]);
        return $this->success(['results' => $results, 'proxy_available' => $runner->available(), 'targets' => collect(config('node_probe.targets'))->map(fn ($target, $key) => ['key' => $key, 'name' => $target['name']])->values()]);
    }

    public function run(Request $request, NodeProbe $probe, ProbeLimiter $limiter)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server,id', 'mode' => 'required|in:tcp,proxy',
            'target' => ['sometimes', Rule::in(array_keys(config('node_probe.targets')))],
            'user_id' => 'nullable|integer|exists:v2_user,id',
        ]);
        $node = Server::findOrFail($params['id']);
        $result = $limiter->run($node->id, function () use ($params, $node, $probe) {
            $user = !empty($params['user_id']) ? User::find($params['user_id']) : null;
            $result = $probe->probe($node, $params['mode'], $params['target'] ?? 'cloudflare', $user);
            // Do not replace a useful previous result with a missing-user/engine/config attempt.
            if (in_array($result['state'], ['ok', 'failed'], true)) ProbeResults::put($node, $result);
            return $result;
        });
        return $result['state'] === 'busy' ? $this->fail([429, $result['message']]) : $this->success($result);
    }
}
