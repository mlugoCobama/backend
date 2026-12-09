<?php

namespace App\Http\Middleware;

use App\Models\UserTwoFactor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

class VerifyTwoFactorAction
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        $userId = $user->getKey();
        $twoFactor = UserTwoFactor::where('external_user_id', $userId)->first();

        // El usuario aún no configura Authenticator
        if (!$twoFactor || !$twoFactor->google2fa_enabled || !$twoFactor->google2fa_secret) {
            return response()->json([
                'code' => '2FA_SETUP_REQUIRED',
                'message' => 'Debes vincular el Authenticator antes de autorizar esta operación.'
            ], 428);
        }

        // Ventana de gracia
        // $graceKey = "2fa_grace_user_{$userId}";
        // if (Cache::has($graceKey)) {
        //     return $next($request);
        // }

        // Leer el código enviado en la cabecera HTTP
        $otpCode = trim((string) $request->header('X-2FA-Code'));

        if ($otpCode === '') {
            return response()->json([
                'code' => '2FA_CODE_REQUIRED',
                'message' => 'Ingresa el código de 6 dígitos del Authenticator para autorizar.'
            ], 403);
        }

        if (!preg_match('/^\d{6}$/', $otpCode)) {
            return response()->json([
                'code' => '2FA_INVALID_FORMAT',
                'message' => 'El código debe contener exactamente 6 dígitos.'
            ], 422);
        }

        // Protección contra reutilización del mismo código en el mismo bloque de tiempo
        $replayKey = "2fa_used_{$userId}_{$otpCode}";
        if (Cache::has($replayKey)) {
            return response()->json([
                'code' => '2FA_CODE_USED',
                'message' => 'Este código ya fue utilizado. Espera al siguiente código en tu app.'
            ], 422);
        }

        // Validar código TOTP (tolerancia = 1 bloque de 30s)
        $google2fa = new Google2FA();
        $isValid = $google2fa->verifyKey($twoFactor->google2fa_secret, $otpCode, 1);

        if (!$isValid) {
            return response()->json([
                'code' => '2FA_INVALID_CODE',
                'message' => 'Código inválido o expirado. Verifica tu app e intenta nuevamente.'
            ], 422);
        }

        // Marcar el código como usado durante 60 segundos
        Cache::put($replayKey, true, now()->addSeconds(60));

        // Ventana de gracia de 5 minutos
        // Cache::put($graceKey, true, now()->addMinutes(5));

        return $next($request);
    }
}
