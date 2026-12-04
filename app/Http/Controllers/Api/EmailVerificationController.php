<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Auth\Events\Verified;

class EmailVerificationController extends Controller
{
    /**
     * Vérifier l'adresse e-mail d'un client.
     */
    public function verify(Request $request, $id, $hash)
    {
        $user = User::findOrFail($id);

        // Vérifier que le lien correspond bien à l'adresse e-mail
        if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            return response()->json([
                'success' => false,
                'message' => 'Le lien de vérification est invalide.',
            ], 403);
        }

        // Vérifier que l'adresse n'a pas déjà été confirmée
        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => true,
                'message' => 'Cette adresse e-mail est déjà vérifiée.',
            ]);
        }

        // Enregistrer la vérification
        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return response()->json([
            'success' => true,
            'message' => 'Votre adresse e-mail a été vérifiée avec succès.',
        ]);
    }

    /**
 * Envoyer ou renvoyer l'e-mail de vérification.
 */
    public function resend(Request $request)
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => true,
                'message' => 'Votre adresse e-mail est déjà vérifiée.',
            ]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Un e-mail de vérification vient de vous être envoyé.',
        ]);
    }
}