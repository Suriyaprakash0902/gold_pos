<?php

namespace App\Services\Support;

use App\Models\IdempotencyKey;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Prevents duplicate bills from double-clicks and network retries.
 * The key row is inserted in its own short transaction (unique constraint wins the race);
 * replays return the stored response; a concurrent duplicate gets 409.
 */
class IdempotencyService
{
    public function __construct(private TenantContext $ctx) {}

    public function run(Request $request, string $endpoint, callable $fn): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');
        if ($key === '' || strlen($key) > 100 || ! preg_match('/^[A-Za-z0-9_\-:.]+$/', $key)) {
            throw new HttpException(400, 'A valid Idempotency-Key header is required for this request.');
        }
        $hash = hash('sha256', json_encode($request->all()));

        $existing = IdempotencyKey::where('key', $key)->first();
        if ($existing) {
            return $this->replay($existing, $hash, $endpoint);
        }

        try {
            $row = IdempotencyKey::create([
                'user_id' => $request->user()->id, 'key' => $key, 'endpoint' => $endpoint,
                'request_hash' => $hash, 'status' => 'processing',
            ]);
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                return $this->replay(IdempotencyKey::where('key', $key)->firstOrFail(), $hash, $endpoint);
            }
            throw $e;
        }

        try {
            /** @var JsonResponse $response */
            $response = $fn();
        } catch (\Throwable $e) {
            // Allow a clean retry with the same key after a failed attempt.
            $row->delete();
            throw $e;
        }

        $row->forceFill([
            'status' => 'completed', 'response_code' => $response->getStatusCode(),
            'response_body' => $response->getData(true),
        ])->save();

        return $response;
    }

    private function replay(IdempotencyKey $row, string $hash, string $endpoint): JsonResponse
    {
        if ($row->endpoint !== $endpoint || $row->request_hash !== $hash) {
            throw new HttpException(422, 'This Idempotency-Key was already used for a different request.');
        }
        if ($row->status !== 'completed') {
            throw new HttpException(409, 'This request is already being processed. Please wait.');
        }

        return response()->json($row->response_body, $row->response_code)->header('Idempotent-Replay', 'true');
    }
}
