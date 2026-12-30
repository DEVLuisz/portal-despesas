<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fotos dos usuários, no disco "fotos":
 *  - legado/<guid>.jpg: importada do HumHub (legado:importar);
 *  - portal/<id>-<aleatório>.jpg: enviada no portal, recortada em quadrado e reduzida para LADO px.
 * Quem remove a própria foto fica com User::FOTO_REMOVIDA, para a sincronização não trazer a do HumHub de volta.
 */
class Fotos
{
    public const LADO = 320;

    public const TAMANHO_MAXIMO_KB = 8192;

    public static function salvarEnvio(User $user, string $arquivo): void
    {
        $conteudo = @file_get_contents($arquivo);
        $imagem = $conteudo !== false ? @imagecreatefromstring($conteudo) : false;
        if (! $imagem) {
            throw ValidationException::withMessages(['foto' => 'Não foi possível ler a imagem. Use JPG, PNG ou WEBP.']);
        }

        $imagem = self::corrigirRotacao($imagem, $arquivo);

        // Recorte quadrado no centro
        $largura = imagesx($imagem);
        $altura = imagesy($imagem);
        $lado = min($largura, $altura);
        $quadro = imagecreatetruecolor(self::LADO, self::LADO);
        imagefill($quadro, 0, 0, imagecolorallocate($quadro, 255, 255, 255)); // PNG transparente fica com fundo branco
        imagecopyresampled($quadro, $imagem, 0, 0, intdiv($largura - $lado, 2), intdiv($altura - $lado, 2),
            self::LADO, self::LADO, $lado, $lado);

        ob_start();
        imagejpeg($quadro, null, 85);
        $jpeg = ob_get_clean();

        $caminho = 'portal/'.$user->id.'-'.Str::lower(Str::random(10)).'.jpg';
        Storage::disk('fotos')->put($caminho, $jpeg);

        self::trocar($user, $caminho);
    }

    public static function remover(User $user): void
    {
        self::trocar($user, User::FOTO_REMOVIDA);
    }

    /** Grava a nova foto e apaga a anterior, se tiver sido enviada no portal (as do HumHub ficam). */
    private static function trocar(User $user, string $nova): void
    {
        $antiga = $user->foto;
        $user->forceFill(['foto' => $nova])->save();

        if ($antiga && str_starts_with($antiga, 'portal/') && $antiga !== $nova) {
            Storage::disk('fotos')->delete($antiga);
        }
    }

    /** Fotos de celular vêm deitadas, com a rotação só no EXIF. */
    private static function corrigirRotacao(\GdImage $imagem, string $arquivo): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $imagem;
        }
        $exif = @exif_read_data($arquivo);
        $graus = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $graus ? (imagerotate($imagem, $graus, 0) ?: $imagem) : $imagem;
    }
}
