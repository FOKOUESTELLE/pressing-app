<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureClientEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Vérifier uniquement les comptes CLIENT
        if ($user && $user->role === 'CLIENT' && !$user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'message' => 'Veuillez vérifier votre adresse e-mail avant de continuer.',
                'email_verified' => false,
            ], 403);
        }

        return $next($request);
    }
}
