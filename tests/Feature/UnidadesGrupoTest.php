<?php

namespace Tests\Feature;

use App\Models\Solicitacao;
use App\Models\Unidade;
use App\Models\User;
use App\Services\FluxoSolicitacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Volt\Volt;
use Tests\TestCase;

/** TI Despesas e TI Compras: unidades separadas, do mesmo grupo (uma enxerga a outra). */
class UnidadesGrupoTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $tiDespesas;

    private Unidade $tiCompras;

    private Unidade $ipiranga;

    private User $diego; // do TI Despesas

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->tiDespesas = Unidade::create(['nome' => 'TI Despesas', 'grupo' => 'TI']);
        $this->tiCompras = Unidade::create(['nome' => 'TI Compras', 'grupo' => 'TI']);
        $this->ipiranga = Unidade::create(['nome' => 'Ipiranga']);
        $this->diego = User::factory()->create(['name' => 'Diego TI', 'unidade_id' => $this->tiDespesas->id]);
    }

    private function abrir(Unidade $u, string $tipo = 'despesa'): Solicitacao
    {
        $autor = User::factory()->create(['unidade_id' => $u->id]);

        return app(FluxoSolicitacao::class)->criar($autor, [
            'tipo' => $tipo, 'unidade_id' => $u->id, 'titulo' => "Boleto {$u->nome}", 'descricao' => null, 'prazo' => null,
        ], []);
    }

    public function test_quem_e_de_uma_unidade_do_grupo_ve_as_duas_e_nao_as_outras(): void
    {
        $despesa = $this->abrir($this->tiDespesas);
        $compra = $this->abrir($this->tiCompras, 'compra');
        $posto = $this->abrir($this->ipiranga);

        $visiveis = Solicitacao::visivelPara($this->diego)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$despesa->id, $compra->id], $visiveis);
        $this->assertTrue($compra->podeSerVistaPor($this->diego));
        $this->assertFalse($posto->podeSerVistaPor($this->diego));

        // Unidade sem grupo continua vendo só a própria
        $pedro = User::factory()->create(['unidade_id' => $this->ipiranga->id]);
        $this->assertSame([$posto->id], Solicitacao::visivelPara($pedro)->pluck('id')->all());
    }

    public function test_tela_inicial_mostra_os_dois_cartoes_do_ti(): void
    {
        $this->actingAs($this->diego);
        $this->get('/')->assertOk()->assertSee('TI Despesas')->assertSee('TI Compras')->assertDontSee('Ipiranga');
    }

    public function test_solicitante_do_ti_escolhe_entre_as_unidades_do_grupo(): void
    {
        $this->actingAs($this->diego);

        $form = Volt::test('solicitacoes.form');
        $this->assertTrue($form->get('escolheUnidade'));
        $this->assertSame(['TI Compras', 'TI Despesas'], $form->get('unidades')->pluck('nome')->all());

        $form->set('tipo', 'compra')->set('unidade_id', (string) $this->tiCompras->id)
            ->set('titulo', 'Boleto e nota - Posto Dragão')->call('salvar')->assertHasNoErrors();
        $this->assertSame($this->tiCompras->id, Solicitacao::latest('id')->first()->unidade_id);

        // Unidade fora do grupo (forçada no navegador) volta para a dele
        Volt::test('solicitacoes.form')->set('tipo', 'despesa')->set('unidade_id', (string) $this->ipiranga->id)
            ->set('titulo', 'Tentativa')->call('salvar');
        $this->assertSame($this->tiDespesas->id, Solicitacao::latest('id')->first()->unidade_id);
    }
}
