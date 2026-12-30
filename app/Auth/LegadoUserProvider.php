<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;

/**
 * Provider de usuários do portal:
 *  - aceita "login" = e-mail ou nome de usuário;
 *  - bloqueia usuários inativos;
 *  - valida senhas migradas do HumHub (bcrypt ou sha512+whirlpool, sempre senha.salt)
 *    e, no primeiro login com sucesso, regrava a senha no formato do Laravel.
 */
class LegadoUserProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(array $credentials)
    {
        if (! array_key_exists('login', $credentials)) {
            return parent::retrieveByCredentials($credentials);
        }

        $login = mb_strtolower(trim((string) $credentials['login']));

        if ($login === '') {
            return null;
        }

        return $this->newModelQuery()
            ->where(fn ($q) => $q->whereRaw('lower(email) = ?', [$login])->orWhereRaw('lower(username) = ?', [$login]))
            ->first();
    }

    public function validateCredentials(Authenticatable $user, array $credentials): bool
    {
        $plain = (string) ($credentials['password'] ?? '');

        if ($plain === '' || ! $user->ativo) {
            return false;
        }

        if ($user->password) {
            return parent::validateCredentials($user, $credentials);
        }

        if (! $user->legado_senha_hash || ! $this->validaSenhaLegado($user, $plain)) {
            return false;
        }

        // Converte para o formato do Laravel e descarta o hash antigo
        $user->forceFill([
            'password' => Hash::make($plain),
            'legado_senha_algoritmo' => null,
            'legado_senha_hash' => null,
            'legado_senha_salt' => null,
        ])->save();

        return true;
    }

    private function validaSenhaLegado(Authenticatable $user, string $plain): bool
    {
        $comSalt = $plain.$user->legado_senha_salt;

        return match ($user->legado_senha_algoritmo) {
            'bcrypt' => password_verify($comSalt, $user->legado_senha_hash),
            'sha512whirlpool' => hash_equals($user->legado_senha_hash, hash('sha512', hash('whirlpool', $comSalt))),
            'sha512' => hash_equals($user->legado_senha_hash, hash('sha512', $comSalt)),
            'sha1md5' => hash_equals($user->legado_senha_hash, sha1(md5($comSalt))),
            default => false,
        };
    }
}
