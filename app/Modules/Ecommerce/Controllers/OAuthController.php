<?php

namespace App\Modules\Ecommerce\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Jobs\SyncEcommerceIntegrationJob;
use App\Modules\Ecommerce\Services\SallaOAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class OAuthController extends Controller
{
    public function __construct(
        protected SallaOAuthService $oauth
    ) {}

    public function connect(Request $request, string $provider): JsonResponse
    {
        if (strtolower($provider) !== 'salla') {
            return response()->json(['success' => false, 'message' => 'Only Salla OAuth is currently available.'], 422);
        }

        try {
            $url = $this->oauth->createAuthorizationUrl(
                (int) $request->user()->tenant_id,
                (int) $request->user()->id
            );

            return response()->json([
                'success' => true,
                'authorization_url' => $url,
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.salla.frontend_url', 'http://localhost:3000'), '/');

        if (strtolower($provider) !== 'salla') {
            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode('Unsupported provider'));
        }

        if ($request->filled('error')) {
            $err = (string) ($request->input('error_description') ?: $request->input('error'));
            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode($err));
        }

        $code = (string) $request->input('code', '');
        $state = (string) $request->input('state', '');

        if ($code === '' || $state === '') {
            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode('Missing authorization code or state.'));
        }

        try {
            $integration = $this->oauth->handleCallback($code, $state);
            SyncEcommerceIntegrationJob::dispatch($integration->id, 'all', 'initial');

            return redirect("{$frontendUrl}/integrations/ecommerce/stores?connected=1&store_id=" . urlencode((string) $integration->id));
        } catch (Throwable $e) {
            return redirect("{$frontendUrl}/integrations/ecommerce/stores?error=" . urlencode($e->getMessage()));
        }
    }
}
