<?php

namespace Tests\Feature;

use App\Models\CentroCusto;
use App\Models\Fornecedor;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\Unidade;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Volt;
use Tests\TestCase;

class InicioPainelAdminTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $ipiranga;

    private Unidade $dragao;

    private User $pedro;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ipiranga = Unidade::create(['nome' => 'Ipiranga']);
        $this->dragao = Unidade::create(['nome' => 'Dragão']);
        $this->pedro = User::factory()->create(['unidade_id' => $this->ipiranga->id]);
        $this->admin = User::factory()->create(['perfil' => 'admin', 'username' => 'ana.admin']);
    }

    private function solicitacao(Unidade $u, User $autor, string $titulo, string $status = 'aberta'): Solicitacao
    {
        return Solicitacao::create(['tipo' => 'despesa', 'unidade_id' => $u->id, 'titulo' => $titulo, 'status' => $status, 'solicitante_id' => $autor->id]);
    }

    public function test_inicio_mostra_unidades_e_so_as_pendencias_do_usuario(): void
    {
        $outro = User::factory()->create(['unidade_id' => $this->dragao->id]);
        $this->solicitacao($this->ipiranga, $this->pedro, 'Minha aberta');
        $this->solicitacao($this->ipiranga, $this->pedro, 'Minha concluída', 'concluida');
        $this->solicitacao($this->ipiranga, $outro, 'Do colega, mesma unidade');
        $vinculada = $this->solicitacao($this->dragao, $outro, 'Do Dragão, sou atribuído');
        $vinculada->participantes()->create(['user_id' => $this->pedro->id, 'papel' => 'atribuido']);
        $this->solicitacao($this->dragao, $outro, 'Do Dragão, sem vínculo');

        $this->actingAs($this->pedro);
        Volt::test('inicio')
            ->assertSee('Ipiranga')
            ->assertSee('Dragão')            // tem solicitação visível no Dragão
            ->assertSee('Minha aberta')
            ->assertSee('Do Dragão, sou atribuído')
            ->assertSee('Atribuído')
            ->assertDontSee('Minha concluída')
            ->assertDontSee('Do colega, mesma unidade')
            ->assertDontSee('Do Dragão, sem vínculo')
            ->set('papel', 'abri')
            ->assertSee('Minha aberta')
            ->assertDontSee('Do Dragão, sou atribuído');
    }

    public function test_login_leva_para_a_tela_inicial(): void
    {
        $user = User::factory()->create(['username' => 'pedro.ipiranga']);

        Volt::test('auth.login')
            ->set('usuario', 'pedro.ipiranga')
            ->set('password', 'password')
            ->call('login')
            ->assertRedirect(route('home', absolute: false));
    }

    public function test_painel_mostra_os_numeros_do_mes_e_pendencias_por_responsavel(): void
    {
        $marina = User::factory()->create(['name' => 'Marina Matriz', 'perfil' => 'matriz']);
        $s1 = $this->solicitacao($this->ipiranga, $this->pedro, 'A');
        $s1->participantes()->create(['user_id' => $marina->id, 'papel' => 'responsavel']);
        $s1->itens()->create(['descricao' => 'x', 'valor' => 1500.25]);
        $s2 = $this->solicitacao($this->dragao, $this->pedro, 'B', 'concluida');
        $s2->update(['concluido_em' => now(), 'concluido_por' => $marina->id]);

        $this->actingAs($marina);
        $c = Volt::test('painel');
        $n = $c->instance()->numeros;
        $this->assertSame(2, $n['abertas']);
        $this->assertSame(1, $n['concluidas']);
        $this->assertSame(1, $n['em_aberto']);
        $this->assertSame(1500.25, $n['valor']);
        $c->assertSee('R$ 1.500,25')->assertSee('Marina Matriz');

        // Filtro por unidade
        $c->set('unidade', (string) $this->dragao->id);
        $this->assertSame(1, $c->instance()->numeros['abertas']);
    }

    public function test_so_admin_entra_na_administracao(): void
    {
        $this->actingAs($this->pedro)->get(route('admin.usuarios'))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('admin.cadastros'))->assertForbidden();
        $this->actingAs(User::factory()->create(['perfil' => 'matriz']))->get(route('admin.usuarios'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.usuarios'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.cadastros'))->assertOk();
    }

    public function test_admin_cria_usuario_que_consegue_entrar(): void
    {
        $this->actingAs($this->admin);
        Volt::test('admin.usuarios')
            ->call('novo')
            ->set('name', 'Nova Pessoa')
            ->set('username', 'nova.pessoa')
            ->set('email', 'Nova@Example.com')
            ->set('perfilForm', 'solicitante')
            ->set('unidadeForm', (string) $this->dragao->id)
            ->set('senha', 'senha-segura-1')
            ->call('salvar')
            ->assertHasNoErrors();

        $u = User::where('username', 'nova.pessoa')->sole();
        $this->assertSame('nova@example.com', $u->email);
        $this->assertSame($this->dragao->id, $u->unidade_id);

        Auth::logout();
        $this->assertTrue(Auth::attempt(['login' => 'nova.pessoa', 'password' => 'senha-segura-1']));
    }

    public function test_admin_exclui_usuario_sem_perder_o_historico_e_pode_restaurar(): void
    {
        $s = $this->solicitacao($this->ipiranga, $this->pedro, 'Antiga');
        Historico::create(['solicitacao_id' => $s->id, 'user_id' => $this->pedro->id, 'acao' => 'criada', 'created_at' => now()]);

        $this->actingAs($this->admin);
        Volt::test('admin.usuarios')->call('excluir', $this->pedro->id);

        $this->assertSoftDeleted($this->pedro);
        $this->assertSame($this->pedro->name, $s->fresh()->solicitante->name, 'O nome continua no histórico');
        $this->assertSame($this->pedro->name, Historico::sole()->usuario->name);

        Auth::logout();
        $this->assertFalse(Auth::attempt(['login' => $this->pedro->email, 'password' => 'password']));

        $this->actingAs($this->admin);
        Volt::test('admin.usuarios')->call('restaurar', $this->pedro->id);
        $this->assertNotSoftDeleted($this->pedro);
    }

    public function test_admin_nao_exclui_nem_rebaixa_a_si_mesmo(): void
    {
        $this->actingAs($this->admin);

        Volt::test('admin.usuarios')->call('excluir', $this->admin->id)->assertStatus(422);

        Volt::test('admin.usuarios')
            ->call('editar', $this->admin->id)
            ->set('perfilForm', 'solicitante')
            ->call('salvar')
            ->assertHasErrors('perfilForm');

        $this->assertSame('admin', $this->admin->fresh()->perfil->value);
    }

    public function test_cadastros_juntam_fornecedores_duplicados(): void
    {
        $certo = Fornecedor::create(['nome' => 'ALFADIESEL']);
        $errado = Fornecedor::create(['nome' => 'ALFADIESEL COMERCIO', 'cnpj' => '12345678000199']);
        $s = $this->solicitacao($this->ipiranga, $this->pedro, 'X');
        $item = $s->itens()->create(['descricao' => 'ALFADIESEL COMERCIO', 'fornecedor_id' => $errado->id]);

        $this->actingAs($this->admin);
        Volt::test('admin.cadastros')
            ->call('prepararMescla', $errado->id)
            ->set('mesclarPara', (string) $certo->id)
            ->call('mesclar')
            ->assertHasNoErrors();

        $this->assertSame($certo->id, $item->fresh()->fornecedor_id);
        $this->assertNull(Fornecedor::find($errado->id));
        $this->assertSame('12345678000199', $certo->fresh()->cnpj);
    }

    public function test_cadastro_usado_e_desativado_em_vez_de_excluido(): void
    {
        $usado = CentroCusto::create(['nome' => 'REVENDA']);
        $livre = CentroCusto::create(['nome' => 'NUNCA USADO']);
        $this->solicitacao($this->ipiranga, $this->pedro, 'X')->itens()->create(['descricao' => 'a', 'centro_custo_id' => $usado->id]);

        $this->actingAs($this->admin);
        Volt::test('admin.cadastros')->set('aba', 'centros')->call('excluir', $usado->id)->call('excluir', $livre->id);

        $this->assertFalse($usado->fresh()->ativo);
        $this->assertNull(CentroCusto::find($livre->id));
    }

    public function test_mensagens_de_validacao_em_portugues(): void
    {
        $this->actingAs($this->admin);
        Volt::test('admin.usuarios')
            ->call('novo')
            ->call('salvar')
            ->assertHasErrors('name')
            ->assertSee('O campo nome é obrigatório.');
    }
}
