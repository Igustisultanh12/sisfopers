<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LogControllerActivity
{
    /**
     * Memproses dan mencatat seluruh aktivitas pengaksesan Controller ke storage/logs/laravel.log
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startTime = microtime(true);

        $response = $next($request);

        $executionTime = round((microtime(true) - $startTime) * 1000, 2);

        // Abaikan asset statis / build internal
        if ($request->is('_debugbar/*', 'vendor/*', 'build/*', 'storage/*')) {
            return $response;
        }

        $userId = auth()->check() ? auth()->id() : 'GUEST';
        $username = auth()->check() ? auth()->user()->username : 'Guest';
        $role = (auth()->check() && auth()->user()->role) ? auth()->user()->role->name : '-';

        $method = $request->method();
        // Path saja: query string bisa berisi token (mis. tautan lepas perangkat) atau kata sandi.
        $url = $request->url();
        $routeName = $request->route() ? $request->route()->getName() : '-';
        $ip = $request->ip();
        $status = $response->getStatusCode();

        // Sanitasi parameter sensitif
        $input = $request->except([
            'password', 'password_confirmation', 'current_password', '_token', 'secret', 'code',
            'token', 'otp', 'otp_code', 'pwd', 'dob', 'identity', 'nik', 'nikc', 'fcm_token',
            'passcode', 'guest_passcode', 'cf-turnstile-response', 'turnstile_token',
        ]);

        Log::info("CONTROLLER ACTIVITY: [{$method}] {$url} | Status: {$status} | User: {$username} (ID: {$userId}, Role: {$role}) | Route: {$routeName} | IP: {$ip} | Duration: {$executionTime}ms", [
            'method' => $method,
            'url' => $url,
            'route' => $routeName,
            'user_id' => $userId,
            'username' => $username,
            'role' => $role,
            'status' => $status,
            'ip' => $ip,
            'duration_ms' => $executionTime,
            'payload' => !empty($input) ? $input : null,
        ]);

        return $response;
    }
}
