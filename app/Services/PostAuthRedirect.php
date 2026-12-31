<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PostAuthRedirect
{
    public function to(Request $request, ?string $fallback = null): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        $intended = $request->session()->pull('url.intended');
        $role = UserRole::tryFrom((string) $user->role);
        $isOwner = $role === UserRole::OWNER_CAFFE;

        if ($isOwner && ! $user->ownedCafe) {
            return redirect()->away(route('profile.edit', absolute: false));
        }

        $canUsePos = $isOwner || ($role === UserRole::CASHIER
            && $user->cafe
            && Gate::forUser($user)->allows('viewPos', $user->cafe));

        $dashboard = $role === UserRole::ADMIN
            ? route('admin.index', absolute: false)
            : ($role === null ? null : route('dashboard.role', ['role' => $role->value], absolute: false));
        $pos = route('pos', absolute: false);
        $profile = route('profile.edit', absolute: false);
        $allowedPaths = ['/', route('pricing', absolute: false), $profile];

        if ($role !== null && ($role !== UserRole::CASHIER || $canUsePos) && $role !== UserRole::ADMIN) {
            $allowedPaths[] = route('dashboard', absolute: false);
            $allowedPaths[] = $dashboard;
        }

        if ($role === UserRole::ADMIN) {
            $allowedPaths[] = route('admin.monetization.manual-payments.accounts.index', absolute: false);
        }

        if ($canUsePos) {
            $allowedPaths[] = $pos;
        }

        $fallback = $role === UserRole::CASHIER
            ? ($canUsePos ? $pos : $profile)
            : ($fallback ?? $dashboard ?? $profile);
        $parts = $this->internalUrl($intended, $request);

        if ($parts === null || ! in_array($parts['path'], $allowedPaths, true)) {
            return redirect()->away($fallback);
        }

        return redirect()->away($this->relativeUrl($parts));
    }

    public function validationDestination(Request $request, string $fallback): string
    {
        $parts = $this->internalUrl(url()->previous(), $request);

        return $parts !== null && $parts['path'] === parse_url($fallback, PHP_URL_PATH)
            ? $this->relativeUrl($parts)
            : $fallback;
    }

    /** @param array{path: string, query?: string, fragment?: string} $parts */
    private function relativeUrl(array $parts): string
    {
        return $parts['path']
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    /** @return array{path: string, query?: string, fragment?: string}|null */
    private function internalUrl(mixed $url, Request $request): ?array
    {
        if (! is_string($url) || $url === '' || str_starts_with($url, '//')
            || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if (! str_starts_with($url, '/')) {
            $scheme = strtolower($parts['scheme'] ?? '');
            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

            if ($scheme !== $request->getScheme() || $port !== (int) $request->getPort()
                || strtolower($parts['host'] ?? '') !== strtolower($request->getHost())) {
                return null;
            }
        }

        return ['path' => $parts['path'] ?? '/', ...array_intersect_key($parts, ['query' => true, 'fragment' => true])];
    }
}
