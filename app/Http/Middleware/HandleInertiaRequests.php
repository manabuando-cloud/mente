<?php

namespace App\Http\Middleware;

use App\Models\TroubleCase;
use App\Services\HealthCheck;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar' => $user->avatar,
                    'is_admin' => $user->isAdmin(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            // 自動処理・バックアップの異常（管理者にだけ出す）
            'problems' => fn () => $user?->isAdmin() ? array_values(app(HealthCheck::class)->problems()) : [],
            'pendingCount' => fn () => $user ? TroubleCase::where('review_status', TroubleCase::REVIEW_PENDING)->count() : 0,
        ];
    }
}
