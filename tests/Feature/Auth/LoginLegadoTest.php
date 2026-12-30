<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Login de usuários migrados do HumHub, que mantêm a senha antiga. */
class LoginLegadoTest extends TestCase
{
    use RefreshDatabase;

    private function usuarioLegado(string $algoritmo, string $senha): User
    {
        $salt = 'c0ffee00-1111-4222-8333-444455556666';
        $hash = match ($algoritmo) {
            'bcrypt' => password_hash($senha.$salt, PASSWORD_BCRYPT, ['cost' => 4]),
            'sha512whirlpool' => hash('sha512', hash('whirlpool', $senha.$salt)),
        };

        $user = User::factory()->create(['username' => 'fulano', 'email' => 'fulano@example.com']);
        $user->forceFill([
            'password' => null,
            'legado_senha_algoritmo' => $algoritmo,
            'legado_senha_hash' => $hash,
            'legado_senha_salt' => $salt,
        ])->save();

        return $user;
    }

    public static function algoritmos(): array
    {
        return [['bcrypt'], ['sha512whirlpool']];
    }

    #[DataProvider('algoritmos')]
    public function test_entra_com_a_senha_do_humhub_e_converte_para_o_laravel(string $algoritmo): void
    {
        $user = $this->usuarioLegado($algoritmo, 'Senha@Antiga1');

        Volt::test('auth.login')->set('usuario', 'fulano')->set('password', 'Senha@Antiga1')->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);

        $user->refresh();
        $this->assertNull($user->legado_senha_hash);
        $this->assertNull($user->legado_senha_salt);
        $this->assertTrue(Hash::check('Senha@Antiga1', $user->password));
    }

    public function test_senha_errada_nao_entra_e_nao_apaga_a_senha_antiga(): void
    {
        $user = $this->usuarioLegado('bcrypt', 'Senha@Antiga1');

        Volt::test('auth.login')->set('usuario', 'fulano')->set('password', 'errada')->call('login')
            ->assertHasErrors('usuario');

        $this->assertGuest();
        $this->assertNotNull($user->refresh()->legado_senha_hash);
    }

    public function test_entra_pelo_email_sem_diferenciar_maiusculas(): void
    {
        $this->usuarioLegado('bcrypt', 'Senha@Antiga1');

        Volt::test('auth.login')->set('usuario', 'Fulano@example.com')->set('password', 'Senha@Antiga1')->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticated();
    }

    public function test_usuario_inativo_nao_entra(): void
    {
        $user = User::factory()->create(['username' => 'inativo', 'ativo' => false]);

        Volt::test('auth.login')->set('usuario', 'inativo')->set('password', 'password')->call('login')
            ->assertHasErrors('usuario');

        $this->assertGuest();
    }
}
