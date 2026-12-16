<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class VerifyFirebaseAdmin
{
    public function __construct(private readonly CacheManager $cache) {}

    public function handle(Request $request, Closure $next): Response
    {
        $projectId = config('services.firebase.project_id');
        $token = $request->bearerToken();

        if (! is_string($projectId) || $projectId === '' || ! is_string($token) || $token === '') {
            return new JsonResponse(['success' => false, 'message' => 'Sesi admin tidak valid.'], 401);
        }

        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return new JsonResponse(['success' => false, 'message' => 'Sesi admin tidak valid.'], 401);
            }

            $header = json_decode($this->decodeBase64Url($parts[0]), true, flags: JSON_THROW_ON_ERROR);
            $claims = json_decode($this->decodeBase64Url($parts[1]), true, flags: JSON_THROW_ON_ERROR);
            $keyId = $header['kid'] ?? null;
            $signature = $this->decodeBase64Url($parts[2]);

            if (($header['alg'] ?? null) !== 'RS256' || ! is_string($keyId) || $signature === '') {
                return new JsonResponse(['success' => false, 'message' => 'Sesi admin tidak valid.'], 401);
            }

            $certificates = $this->cache->remember('firebase.securetoken.certificates', now()->addHour(), function (): array {
                $response = Http::timeout(8)->get('https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com');
                $response->throw();

                return $response->json();
            });

            $certificate = $certificates[$keyId] ?? null;
            $validSignature = is_string($certificate)
                && openssl_verify($parts[0].'.'.$parts[1], $signature, $certificate, OPENSSL_ALGO_SHA256) === 1;
            $now = now()->timestamp;
            $firebase = $claims['firebase'] ?? [];
            $validClaims = ($claims['aud'] ?? null) === $projectId
                && ($claims['iss'] ?? null) === 'https://securetoken.google.com/'.$projectId
                && is_string($claims['sub'] ?? null)
                && ($claims['sub'] ?? '') !== ''
                && is_string($claims['email'] ?? null)
                && ($claims['email'] ?? '') !== ''
                && ($firebase['sign_in_provider'] ?? null) !== 'anonymous'
                && is_numeric($claims['exp'] ?? null)
                && (int) $claims['exp'] > $now
                && is_numeric($claims['iat'] ?? null)
                && (int) $claims['iat'] <= $now + 60;

            if (! $validSignature || ! $validClaims) {
                return new JsonResponse(['success' => false, 'message' => 'Akses hanya untuk akun admin yang masuk.'], 403);
            }

            $request->attributes->set('firebase_admin_uid', $claims['sub']);

            return $next($request);
        } catch (\Throwable $exception) {
            report($exception);

            return new JsonResponse(['success' => false, 'message' => 'Verifikasi akun admin gagal.'], 503);
        }
    }

    private function decodeBase64Url(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
