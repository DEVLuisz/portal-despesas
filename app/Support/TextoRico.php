<?php

namespace App\Support;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Renderiza o Markdown herdado do HumHub (descrições e comentários) com segurança:
 * HTML digitado é escapado, links inseguros são bloqueados, quebras de linha simples são mantidas,
 * "file-guid:<guid>" vira o link do anexo e "mention:<guid>" vira só o nome.
 */
class TextoRico
{
    /**
     * @param  array<string,int>  $anexosPorGuid  legado_file_guid → id do anexo
     */
    public static function render(?string $texto, array $anexosPorGuid = []): HtmlString
    {
        if ($texto === null || trim($texto) === '') {
            return new HtmlString('');
        }

        $texto = preg_replace_callback(
            '/file-guid:([0-9a-f\-]{36})/i',
            fn ($m) => isset($anexosPorGuid[$m[1]]) ? route('anexos.show', $anexosPorGuid[$m[1]]) : '#anexo-indisponivel',
            $texto
        );

        // [Nome](mention:guid "url") → **Nome**
        $texto = preg_replace('/\[([^\]]+)\]\(mention:[^)]*\)/u', '**$1**', $texto);

        return new HtmlString(Str::markdown($texto, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]));
    }
}
