<?php

namespace App\Support;

use Illuminate\Support\Str;

class Arquivos
{
    /** Extensões aceitas nos anexos novos (notas, boletos, comprovantes, planilhas). */
    public const EXTENSOES = 'pdf,jpg,jpeg,png,gif,webp,xml,txt,csv,doc,docx,xls,xlsx,ods,odt,zip,rar,7z,eml,msg';

    /** Tamanho máximo de cada anexo, em KB (Livewire/validação). */
    public const MAX_KB = 30720;

    /** Nome de arquivo seguro para Windows/Linux, preservando a extensão. */
    public static function nomeSeguro(string $nome): string
    {
        $nome = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '_', $nome);
        $nome = trim($nome, ' .');
        $ext = pathinfo($nome, PATHINFO_EXTENSION);
        $base = Str::limit(pathinfo($nome, PATHINFO_FILENAME), 120, '');

        return ($base !== '' ? $base : 'arquivo').($ext !== '' ? '.'.Str::limit($ext, 10, '') : '');
    }
}
