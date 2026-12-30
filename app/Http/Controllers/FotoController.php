<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Foto de um usuário (inclusive de excluídos, que seguem no histórico). Só para quem está logado.
 * A URL leva ?v=<versão>, então o navegador pode guardar a imagem por bastante tempo.
 */
class FotoController extends Controller
{
    private const TIPOS = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public function __invoke(int $user): StreamedResponse
    {
        $foto = User::withTrashed()->whereKey($user)->value('foto');
        $disco = Storage::disk('fotos');
        abort_unless($foto && $disco->exists($foto), 404);

        return $disco->response($foto, basename($foto), [
            'Content-Type' => self::TIPOS[strtolower(pathinfo($foto, PATHINFO_EXTENSION))] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }
}
