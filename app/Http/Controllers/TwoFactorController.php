<?php

namespace App\Http\Controllers;

use App\Models\UserTwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorController extends Controller
{

    public function generarSecreto(Request $request): JsonResponse
    {
        $user = $request->user();
        $google2fa = new Google2FA();

        $existing = UserTwoFactor::where('external_user_id', $user->getKey())->first();
        if ($existing && $existing->google2fa_enabled) {
            return response()->json([
                'message' => 'La autenticación en dos pasos ya está activa en tu cuenta.'
            ], 409);
        }

        $secret = $google2fa->generateSecretKey();

        UserTwoFactor::updateOrCreate(
            ['external_user_id' => $user->getKey()],
            [
                'google2fa_secret' => $secret,
                'google2fa_enabled' => false,
            ]
        );

        $accountIdentifier = $user->name;

        $qrUrl = $google2fa->getQRCodeUrl(
            config('app.name'),
            $accountIdentifier,
            $secret
        );

        return response()->json([
            'secret' => $secret,
            'qr_url' => $qrUrl,
        ]);
    }

    /**
     * Verifica el primer código de 6 dígitos y activa el 2FA.
     */
    public function confirmarActivacion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'external_user_id' => ['required', 'integer'],
            'code'             => ['required', 'digits:6'],
        ]);

        $twoFactor = UserTwoFactor::where('external_user_id', $validated['external_user_id'])->firstOrFail();

        if ($twoFactor->google2fa_enabled) {
            return response()->json([
                'message' => 'El 2FA de este usuario ya fue confirmado previamente.'
            ], 409);
        }

        $google2fa = new Google2FA();
        $valid = $google2fa->verifyKey($twoFactor->google2fa_secret, $validated['code'], 1);

        if (! $valid) {
            return response()->json([
                'message' => 'El código de verificación es incorrecto o ha expirado.'
            ], 422);
        }

        DB::transaction(function () use ($twoFactor) {
            $twoFactor->update([
                'google2fa_enabled' => 1,
                'confirmed_at'      => now(),
            ]);
        });

        return response()->json([
            'message' => '2FA activado y vinculado correctamente.'
        ]);
    }

    /**
     * Consulta rápida para que el frontend sepa si el usuario ya tiene 2FA activo.
     */
    public function estado(Request $request): JsonResponse
    {
        $twoFactor = UserTwoFactor::where('external_user_id', $request->user()->getKey())->first();

        return response()->json([
            'enabled' => (bool) ($twoFactor?->google2fa_enabled ?? false),
        ]);
    }

    public function generarSecretoParaUsuario(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'external_user_id' => ['required', 'integer'],
            'account_label'    => ['required', 'string', 'max:100'],
            'fieldAccess'      => ['nullable', 'string'],
        ]);

        $existing = UserTwoFactor::where('external_user_id', $validated['external_user_id'])->first();

        if ($existing && $existing->google2fa_enabled) {
            return response()->json([
                'message' => 'Este usuario ya tiene el 2FA activo. Debes reiniciarlo primero si deseas reasignarlo.
                (Este paso debe ser realizado por el administrador del sistema)'
            ], 409);
        }

        $google2fa = new Google2FA();
        $secret = $google2fa->generateSecretKey();

        UserTwoFactor::updateOrCreate(
            ['external_user_id' => $validated['external_user_id']],
            [
                'google2fa_secret'  => $secret,
                'google2fa_enabled' => false,
                'field_access'      => $validated['fieldAccess'] ?? null,
                'assigned_by'       => $request->user()->getKey(),
            ]
        );

        $qrUrl = $google2fa->getQRCodeUrl(
            config('app.name'),
            $validated['account_label'],
            $secret
        );

        return response()->json([
            'qr_url' => $qrUrl,
        ]);
    }

    public function reiniciarUsuario(int $externalUserId): JsonResponse
    {
        $deleted = UserTwoFactor::where('external_user_id', $externalUserId)->delete();

        if (! $deleted) {
            return response()->json(['message' => 'El usuario no tenía 2FA configurado.'], 404);
        }

        return response()->json(['message' => 'Configuración 2FA eliminada.']);
    }
}
