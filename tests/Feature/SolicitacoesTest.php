<?php

namespace Tests\Feature;

use App\Models\Anexo;
use App\Models\Solicitacao;
use App\Models\Unidade;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SolicitacoesTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $ipiranga;

    private Unidade $dragao;

    private User $pedro;      // solicitante Ipiranga

    private User $rose;        // solicitante Dragão

    private User $marina;    // matriz

    private Solicitacao $doIpiranga;

    private Solicitacao $doDragao;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ipiranga = Unidade::create(['nome' => 'Ipiranga']);
        $this->dragao = Unidade::create(['nome' => 'Dragão']);

        $this->pedro = User::factory()->create(['unidade_id' => $this->ipiranga->id, 'perfil' => 'solicitante']);
        $this->rose = User::factory()->create(['unidade_id' => $this->dragao->id, 'perfil' => 'solicitante']);
        $this->marina = User::factory()->create(['perfil' => 'matriz']);

        $this->doIpiranga = $this->solicitacao($this->ipiranga, $this->pedro, 'Boletos Posto Ipiranga');
        $this->doDragao = $this->solicitacao($this->dragao, $this->rose, 'Despesas Loja Dragão');
    }

    private function solicitacao(Unidade $unidade, User $autor, string $titulo): Solicitacao
    {
        return Solicitacao::create([
            'tipo' => 'despesa',
            'unidade_id' => $unidade->id,
            'titulo' => $titulo,
            'status' => 'aberta',
            'solicitante_id' => $autor->id,
        ]);
    }

    public function test_solicitante_ve_so_a_propria_unidade_na_lista(): void
    {
        $this->actingAs($this->pedro);

        Volt::test('solicitacoes.index')
            ->assertSee('Boletos Posto Ipiranga')
            ->assertDontSee('Despesas Loja Dragão');
    }

    public function test_matriz_ve_todas_as_unidades(): void
    {
        $this->actingAs($this->marina);

        Volt::test('solicitacoes.index')
            ->assertSee('Boletos Posto Ipiranga')
            ->assertSee('Despesas Loja Dragão')
            ->set('unidade', (string) $this->dragao->id)
            ->assertDontSee('Boletos Posto Ipiranga');
    }

    public function test_solicitante_ve_solicitacao_de_outra_unidade_quando_participa(): void
    {
        $this->doDragao->participantes()->create(['user_id' => $this->pedro->id, 'papel' => 'atribuido']);

        $this->actingAs($this->pedro)->get(route('solicitacoes.show', $this->doDragao))->assertOk();
    }

    public function test_solicitante_nao_abre_detalhe_de_outra_unidade(): void
    {
        $this->actingAs($this->pedro)->get(route('solicitacoes.show', $this->doDragao))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('solicitacoes.show', $this->doIpiranga))->assertOk()->assertSee('Boletos Posto Ipiranga');
    }

    public function test_visitante_e_redirecionado_para_o_login(): void
    {
        $this->get(route('solicitacoes.index'))->assertRedirect(route('login'));
        $this->get(route('solicitacoes.show', $this->doIpiranga))->assertRedirect(route('login'));
    }

    public function test_busca_por_fornecedor_do_item_e_por_numero(): void
    {
        $this->doIpiranga->itens()->create(['descricao' => 'ALFADIESEL']);
        $this->actingAs($this->marina);

        Volt::test('solicitacoes.index')
            ->set('busca', 'alfadiesel')
            ->assertSee('Boletos Posto Ipiranga')
            ->assertDontSee('Despesas Loja Dragão')
            ->set('busca', '#'.$this->doDragao->id)
            ->assertSee('Despesas Loja Dragão')
            ->assertDontSee('Boletos Posto Ipiranga');
    }

    public function test_anexo_so_e_entregue_para_quem_pode_ver(): void
    {
        Storage::fake('anexos');
        Storage::disk('anexos')->put('teste/boleto.pdf', '%PDF-1.4 teste');

        $anexo = Anexo::create([
            'solicitacao_id' => $this->doIpiranga->id,
            'nome_original' => 'boleto.pdf',
            'caminho' => 'teste/boleto.pdf',
            'mime' => 'application/pdf',
            'tamanho' => 14,
            'enviado_por' => $this->pedro->id,
        ]);

        $this->actingAs($this->rose)->get(route('anexos.show', $anexo))->assertForbidden();

        $this->actingAs($this->pedro)->get(route('anexos.show', $anexo))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_texto_do_humhub_e_renderizado_sem_executar_html(): void
    {
        $this->doIpiranga->update(['descricao' => "Favor pagar **PIX**\n<script>alert(1)</script>"]);

        $this->actingAs($this->pedro)->get(route('solicitacoes.show', $this->doIpiranga))
            ->assertOk()
            ->assertSee('<strong>PIX</strong>', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }
}
