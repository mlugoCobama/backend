<?php

namespace Modules\Compras\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class ComentariosCotizacionResource extends JsonResource
{
    private static $usuariosCache = [];
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        $autor = $this->getNombreUsuario($this->user_id);
        return [
            'user_id' => $this->user_id,
            'autor' => $autor['nombre_completo'],
            'motivo' => $this->motivo,
            'tipo_movimiento' => $this->tipo_movimiento,
            'fecha' => $this->fecha
        ];
    }

    private function getNombreUsuario($usuarioId)
    {
        // $cacheKey = $tipoSolicitud . '_' . $usuarioId . '_' . $empresa;
        $cacheKey = $usuarioId;
        if (isset(self::$usuariosCache[$cacheKey])) {
            return self::$usuariosCache[$cacheKey];
        }


        $usuario = UsersResource::collection(DB::connection('intranet')->select('call SOPORTEZM.SP_GetUsuarioId(?)', [$usuarioId]));
        if(count($usuario) > 0){
            $nombreCompleto = trim(($usuario[0]->firstname)  . ' ' . ($usuario[0]->realname));
        }else{
            $nombreCompleto = 'No Disponible';
        }

        if (count($usuario) > 0) {
            $resultado = [
                'nombre_completo' => $nombreCompleto,
                'empresa' => $usuario[0]->empresa ?? null,
            ];
        } else {
            $resultado = [
                'nombre_completo' => 'No asignado',
                'empresa' => null,
            ];
        }

        self::$usuariosCache[$cacheKey] = $resultado;
        return $resultado;
    }
}
