<?php

namespace App\Http\Controllers\Api\V1\Amial;

use App\Http\Controllers\Controller;
use App\Services\RuntimeConfigService;
use App\Services\ServiceControlRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AMIAL-OPERATIONAL-CONFIG-001 — إسقاط عامّ آمن لإعدادات وحالة خدمات تطبيق العميل.
 *
 * يدعم ETag / If-None-Match لتخفيف الحمل على الهواتف، ولا يتضمن أي أسرار أو
 * معرفات موظفين أو ملاحظات داخلية.
 */
class AppConfigController extends Controller
{
    public function __construct(
        private readonly RuntimeConfigService $runtime,
        private readonly ServiceControlRegistry $registry,
    ) {}

    public function show(Request $request): Response
    {
        $payload = $this->buildProjection();
        $etag = '"' . substr( hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE) ?: ''), 0, 32) . '"';

        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
        if ($ifNoneMatch !== '' && $ifNoneMatch === $etag) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'public, max-age=30, must-revalidate',
            ]);
        }

        return new JsonResponse([
            'success' => true,
            'code' => 'OK',
            'data' => $payload,
        ], 200, [
            'ETag' => $etag,
            'Cache-Control' => 'public, max-age=30, must-revalidate',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildProjection(): array
    {
        $services = [];
        foreach (ServiceControlRegistry::CONNECTED_KEYS as $key) {
            try {
                $denial = $this->registry->admissionDenial($key);
                $policy = $this->registry->policy($key);
                $services[$key] = [
                    'intake_open' => $denial === null,
                    'mode' => $denial === null
                        ? ServiceControlRegistry::MODE_RUNNING
                        : ($policy?->mode ?? ServiceControlRegistry::MODE_PAUSE_NEW),
                ];
            } catch (\Throwable) {
                $services[$key] = [
                    'intake_open' => false,
                    'mode' => ServiceControlRegistry::MODE_PAUSE_NEW,
                ];
            }
        }

        return $this->runtime->publicMobileProjection($services);
    }
}
