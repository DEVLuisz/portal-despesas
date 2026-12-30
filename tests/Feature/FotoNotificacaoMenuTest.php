<?php

namespace Tests\Feature;

use App\Models\Unidade;
use App\Models\User;
use App\Services\FluxoSolicitacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

/** Foto do usuário, sino de notificações e menu horizontal/vertical. */
class FotoNotificacaoMenuTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $ipiranga;

    private User $pedro;

    private User $carla;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('fotos');
        Storage::fake('anexos');

        $this->ipiranga = Unidade::create(['nome' => 'Ipiranga']);
        $this->pedro = User::factory()->create(['name' => 'Pedro Ipiranga', 'unidade_id' => $this->ipiranga->id]);
        $this->carla = User::factory()->create(['name' => 'Carla Contas', 'email' => 'carla@sem-email.invalid']);
    }

    private function abrir()
    {
        return app(FluxoSolicitacao::class)->criar($this->pedro, [
            'tipo' => 'despesa', 'unidade_id' => $this->ipiranga->id, 'titulo' => 'Boletos loja', 'descricao' => null, 'prazo' => null,
        ], [], responsaveis: [$this->carla->id]);
    }

    public function test_menu_horizontal_e_o_padrao_e_o_usuario_pode_trocar(): void
    {
        $this->actingAs($this->pedro);
        $this->get('/')->assertOk()->assertSee('data-flux-navbar', false)->assertSee('Menu na lateral');

        $this->from('/solicitacoes')->post(route('preferencias.menu'), ['menu' => 'vertical'])->assertRedirect('/solicitacoes');
        $this->assertTrue($this->pedro->fresh()->menuVertical());
        $this->get('/')->assertOk()->assertDontSee('data-flux-navbar', false)->assertSee('Menu no topo');

        Volt::test('settings.appearance')->assertSet('menu', 'vertical')->set('menu', 'horizontal');
        $this->assertFalse($this->pedro->fresh()->menuVertical());
    }

    public function test_notificacao_aparece_no_sino_mesmo_sem_email_e_some_ao_abrir(): void
    {
        $s = $this->abrir();
        $this->assertSame(1, $this->carla->unreadNotifications()->count());
        $this->assertSame(0, $this->pedro->notifications()->count()); // quem fez a ação não é avisado

        $this->actingAs($this->carla);
        Volt::test('notificacoes.sino')
            ->assertSee('Pedro Ipiranga abriu uma solicitação e incluiu você.')
            ->assertSee($s->numero)
            ->call('abrir', $this->carla->notifications()->first()->id)
            ->assertRedirect(route('solicitacoes.show', $s));
        $this->assertSame(0, $this->carla->unreadNotifications()->count());

        // Abrir a solicitação também marca como lidas as notificações dela
        app(FluxoSolicitacao::class)->comentar($s, $this->pedro, 'Segue o boleto');
        $this->assertSame(1, $this->carla->unreadNotifications()->count());
        $this->get(route('solicitacoes.show', $s))->assertOk();
        $this->assertSame(0, $this->carla->unreadNotifications()->count());
    }

    public function test_marcar_todas_e_pagina_de_notificacoes(): void
    {
        $this->abrir();
        $this->abrir();
        $this->actingAs($this->carla);

        $this->get(route('notificacoes'))->assertOk()->assertSee('Boletos loja');
        Volt::test('notificacoes.sino')->call('marcarTodas');
        $this->assertSame(0, $this->carla->unreadNotifications()->count());
        $this->assertSame(2, $this->carla->notifications()->count());
    }

    public function test_usuario_envia_e_remove_a_propria_foto(): void
    {
        $this->actingAs($this->pedro);
        $this->assertNull($this->pedro->fotoUrl());

        Volt::test('settings.profile')->set('foto', UploadedFile::fake()->image('eu.jpg', 800, 600))->assertHasNoErrors();

        $foto = $this->pedro->fresh()->foto;
        $this->assertStringStartsWith('portal/', $foto);
        Storage::disk('fotos')->assertExists($foto);
        [$largura, $altura] = getimagesizefromstring(Storage::disk('fotos')->get($foto));
        $this->assertSame([320, 320], [$largura, $altura]);
        $this->get($this->pedro->fresh()->fotoUrl())->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        Volt::test('settings.profile')->call('removerFoto');
        $this->assertSame(User::FOTO_REMOVIDA, $this->pedro->fresh()->foto);
        $this->assertNull($this->pedro->fresh()->fotoUrl());
        Storage::disk('fotos')->assertMissing($foto);
    }

    public function test_arquivo_que_nao_e_imagem_e_recusado(): void
    {
        $this->actingAs($this->pedro);
        Volt::test('settings.profile')
            ->set('foto', UploadedFile::fake()->create('boleto.pdf', 100, 'application/pdf'))
            ->assertHasErrors('foto');
        $this->assertNull($this->pedro->fresh()->foto);
    }

    public function test_foto_so_para_quem_esta_logado(): void
    {
        Storage::disk('fotos')->put('legado/abc-12345678.jpg', 'x');
        $this->pedro->forceFill(['foto' => 'legado/abc-12345678.jpg'])->save();

        $this->get(route('fotos.show', $this->pedro->id))->assertRedirect(route('login'));
        $this->actingAs($this->carla)->get(route('fotos.show', $this->pedro->id))->assertOk();
    }
}
