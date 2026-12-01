<?php

namespace App\Services\AI;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AIServiceClient
{
    protected string $baseUrl;

    protected string $token;

    protected int $timeout;

    protected int $trainingTimeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('ai.service_url', 'http://127.0.0.1:8001'), '/');
        $this->token = (string) config('ai.service_token', '');
        $this->timeout = max(2, (int) config('ai.timeout', 30));
        $this->trainingTimeout = max(10, (int) config('ai.training_timeout', 120));
    }

    /**
     * Check AI Microservice health status safely without throwing exceptions.
     *
     * @return array{online: bool, status: string, database_connected: bool, model_ready: bool, model_version: ?string, trained_at: ?string, message: ?string}
     */
    public function health(): array
    {
        try {
            $response = Http::baseUrl($this->baseUrl)
                ->acceptJson()
                ->timeout(min(5, $this->timeout))
                ->get('/health');

            if ($response->successful()) {
                $data = $response->json();

                return [
                    'online' => true,
                    'status' => (string) ($data['status'] ?? 'ok'),
                    'database_connected' => (bool) ($data['database_connected'] ?? false),
                    'model_ready' => (bool) ($data['model_ready'] ?? false),
                    'model_version' => $data['model_version'] ?? null,
                    'trained_at' => $data['trained_at'] ?? null,
                    'message' => null,
                ];
            }

            return [
                'online' => false,
                'status' => 'offline',
                'database_connected' => false,
                'model_ready' => false,
                'model_version' => null,
                'trained_at' => null,
                'message' => 'AI Service phản hồi mã lỗi HTTP '.$response->status().'.',
            ];
        } catch (Throwable $e) {
            Log::warning('AI Service health check failed: '.$e->getMessage());

            return [
                'online' => false,
                'status' => 'offline',
                'database_connected' => false,
                'model_ready' => false,
                'model_version' => null,
                'trained_at' => null,
                'message' => 'Không thể kết nối tới Python AI Service ('.$this->baseUrl.'). Vui lòng kiểm tra tiến trình FastAPI.',
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getTrainingStatus(): array
    {
        return $this->send('GET', '/api/v1/training/status');
    }

    /**
     * @return array<string, mixed>
     */
    public function trainModel(string $dataSource = 'real_orders', int $lookbackDays = 180): array
    {
        return $this->send('POST', '/api/v1/training/train', [
            'data_source' => $dataSource,
            'lookback_days' => $lookbackDays,
        ], $this->trainingTimeout);
    }

    /**
     * @return array<string, mixed>
     */
    public function predictProduct(int $productId, int $horizonDays = 7, string $dataSource = 'real_orders'): array
    {
        return $this->send('POST', '/api/v1/forecast/predict', [
            'product_id' => $productId,
            'horizon_days' => $horizonDays,
            'data_source' => $dataSource,
        ]);
    }

    /**
     * @param  list<int>|null  $productIds
     * @return array<string, mixed>
     */
    public function predictBatch(int $horizonDays = 7, ?array $productIds = null, string $dataSource = 'real_orders'): array
    {
        $payload = [
            'horizon_days' => $horizonDays,
            'data_source' => $dataSource,
        ];

        if ($productIds !== null) {
            $payload['product_ids'] = array_values(array_map('intval', $productIds));
        }

        return $this->send('POST', '/api/v1/forecast/batch', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getForecastHistory(int $limit = 20): array
    {
        return $this->send('GET', '/api/v1/forecast/history', ['limit' => $limit]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getEvaluationMetrics(): array
    {
        return $this->send('GET', '/api/v1/evaluation/metrics');
    }

    /**
     * @param  array<string, int|float>  $policy
     * @return array<string, mixed>
     */
    public function getInventoryRecommendations(int $horizonDays = 7, array $policy = []): array
    {
        $query = array_merge(['horizon_days' => $horizonDays], array_filter($policy, static fn ($v): bool => $v !== null));

        return $this->send('GET', '/api/v1/inventory/recommendations', $query);
    }

    protected function client(?int $customTimeout = null): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'X-AI-Service-Token' => $this->token,
            ])
            ->timeout($customTimeout ?? $this->timeout);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function send(string $method, string $uri, array $payload = [], ?int $customTimeout = null): array
    {
        try {
            $request = $this->client($customTimeout);

            /** @var Response $response */
            if (strtoupper($method) === 'GET') {
                $response = $request->get($uri, $payload);
            } else {
                $response = $request->post($uri, $payload);
            }

            if ($response->successful()) {
                return [
                    'success' => true,
                    'online' => true,
                    'status_code' => $response->status(),
                    'data' => $response->json() ?? [],
                    'error_code' => null,
                    'message' => null,
                ];
            }

            $body = $response->json();
            $detail = is_array($body) ? ($body['detail'] ?? null) : null;
            $errorCode = is_array($detail) ? ($detail['code'] ?? 'api_error') : 'api_error';
            $errorMessage = is_array($detail)
                ? ($detail['message'] ?? 'Yêu cầu tới AI Service không thành công.')
                : (is_string($detail) ? $detail : 'AI Service trả về mã lỗi HTTP '.$response->status().'.');

            if ($response->status() === 401 || $response->status() === 403) {
                $errorCode = 'unauthorized';
                $errorMessage = 'Xác thực nội bộ AI Service thất bại (kiểm tra cấu hình AI_SERVICE_TOKEN).';
            }

            return [
                'success' => false,
                'online' => true,
                'status_code' => $response->status(),
                'data' => [],
                'error_code' => (string) $errorCode,
                'message' => (string) $errorMessage,
            ];
        } catch (ConnectionException $e) {
            Log::warning("AI Service connection/timeout error [{$method} {$uri}]: ".$e->getMessage());

            $isTimeout = str_contains(strtolower($e->getMessage()), 'timed out')
                || str_contains(strtolower($e->getMessage()), 'timeout')
                || str_contains(strtolower($e->getMessage()), 'operation timed out');

            return [
                'success' => false,
                'online' => false,
                'status_code' => 0,
                'data' => [],
                'error_code' => $isTimeout ? 'timeout' : 'service_offline',
                'message' => $isTimeout
                    ? 'Yêu cầu tới AI Service bị quá thời gian chờ (Timeout). Vui lòng thử lại.'
                    : 'Python AI Service hiện đang ngoại tuyến (Offline). Website thương mại điện tử vẫn hoạt động bình thường.',
            ];
        } catch (Throwable $e) {
            Log::error("Unexpected AI Service client error [{$method} {$uri}]: ".$e->getMessage());

            return [
                'success' => false,
                'online' => false,
                'status_code' => 0,
                'data' => [],
                'error_code' => 'unexpected_error',
                'message' => 'Không thể giao tiếp với AI Service lúc này.',
            ];
        }
    }
}
