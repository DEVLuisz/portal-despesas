<?php

namespace App\Http\Controllers;

use App\Models\Anexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Entrega um anexo somente para quem pode ver a solicitação.
 * PDFs e imagens abrem no navegador; o resto (ou ?baixar=1) é baixado.
 */
class AnexoController extends Controller
{
    private const EXIBIVEIS = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    public function __invoke(Request $request, Anexo $anexo): StreamedResponse
    {
        Gate::authorize('view', $anexo->solicitacao);

        $disco = Storage::disk('anexos');
        abort_unless($disco->exists($anexo->caminho), 404, 'Arquivo não encontrado no servidor.');

        $mime = in_array($anexo->mime, self::EXIBIVEIS, true) ? $anexo->mime : 'application/octet-stream';
        $inline = $mime !== 'application/octet-stream' && ! $request->boolean('baixar');

        return $disco->response($anexo->caminho, $anexo->nome_original, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ], $inline ? 'inline' : 'attachment');
    }
}
