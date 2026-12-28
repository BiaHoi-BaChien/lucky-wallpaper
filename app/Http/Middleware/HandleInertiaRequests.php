<?php

namespace App\Http\Middleware;

use App\Services\NotionClient;
use Closure;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);

        if ($response->headers->has('X-Inertia')
            || str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            // Prevent mobile tab restoration from displaying cached Inertia JSON as a page.
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            'auth' => [
                'user' => $request->user(),
            ],
            'integrations' => [
                'notion' => [
                    'configured' => app(NotionClient::class)->isConfigured(),
                ],
            ],
            'flash' => [
                'operationId' => fn () => $request->session()->get('operationId'),
                'status' => fn () => $request->session()->get('status'),
            ],
        ]);
    }
}
