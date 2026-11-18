<?php

namespace App\Http\Controllers;

use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Release marker from CI:
 *   curl -X POST https://perf.example.com/api/deploys \
 *     -H "Authorization: Bearer $PERFWATCH_DEPLOY_TOKEN" \
 *     -d release=v1.42.0 -d note="Checkout refactor"
 */
class DeployController extends Controller
{
    public function __invoke(Request $request)
    {
        $token = (string) $request->bearerToken();
        $site = $token !== '' ? Site::where('deploy_token', $token)->first() : null;

        if (! $site) {
            return response()->json(['error' => 'Unknown deploy token'], 401);
        }

        $data = $request->validate([
            'release' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'deployed_at' => ['nullable', 'date'],
        ]);

        $deploy = $site->deploys()->create([
            'release' => $data['release'],
            'note' => $data['note'] ?? null,
            'deployed_at' => isset($data['deployed_at']) ? Carbon::parse($data['deployed_at']) : now(),
        ]);

        return response()->json(['id' => $deploy->id], 201);
    }
}
