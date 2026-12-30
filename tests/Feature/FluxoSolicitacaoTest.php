<?php

namespace Tests\Feature;

use App\Models\Anexo;
use App\Models\Fornecedor;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\Unidade;
use App\Models\User;
use App\Notifications\SolicitacaoAtualizada;
use App\Services\FluxoSolicitacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class FluxoSolicitacaoTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $ipiranga;

    private User $pedro;     // solicitante do Ipiranga

    private User $carla;     // solicitante sem unidade, responsável pelas despesas (Contas a Pagar)

    private User $marina;   // matriz

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('anexos');

        $this->ipiranga = Unidade::create(['nome' => 'Ipiranga']);
        $this->pedro = User::factory()->create(['name' => 'Pedro Ipiranga', 'unidade_id' => $this->ipiranga->id]);
        $this->carla = User::factory()->create(['name' => 'Carla Contas']);
        $this->marina = User::factory()->create(['name' => 'Marina Matriz', 'perfil' => 'matriz']);
        $this->admin = User::factory()->create(['name' => 'Ana Admin', 'perfil' => 'admin']);
    }

    private function abrir(array $itens = [['fornecedor' => 'ALFADIESEL', 'valor' => 100.5]]): Solicitacao
    {
        return app(FluxoSolicitacao::class)->criar($this->pedro, [
            'tipo' => 'despesa', 'unidade_id' => $this->ipiranga->id, 'titulo' => 'Boletos loja', 'descricao' => null, 'prazo' => null,
        ], $itens, responsaveis: [$this->carla->id]);
    }

    public function test_solicitante_abre_pelo_formulario_com_pontos_anexos_e_responsavel(): void
    {
        Fornecedor::create(['nome' => 'ALFADIESEL COMERCIO']);
        $this->actingAs($this->pedro);

        Volt::test('solicitacoes.form')
            ->set('tipo', 'despesa')
            ->set('titulo', 'Notas e boletos de revenda')
            ->set('descricao', 'Segue a nota e o boleto.')
            ->set('novoPonto', 'alfadiesel comercio - NF 6637 - R$ 1.234,56 - venc. 10/01/2027 - boleto')
            ->call('adicionarPonto')
            ->set('novoPonto', 'Conferir a entrega') // digitado e não incluído com "+": também vale
            ->set('arquivos', [UploadedFile::fake()->create('nota.pdf', 120, 'application/pdf')])
            ->set('responsaveis', [(string) $this->carla->id])
            ->call('atribuirAMim', 'atribuidos')
            ->call('salvar')
            ->assertHasNoErrors()
            ->assertRedirect();

        $s = Solicitacao::sole();
        $this->assertSame($this->ipiranga->id, $s->unidade_id);
        $this->assertSame('aberta', $s->status->value);
        $this->assertFalse($s->requer_revisao);
        $this->assertSame('2027-01-10', $s->prazo->format('Y-m-d'), 'Sem agendamento, vale o primeiro vencimento lido dos pontos');

        [$item, $outro] = $s->itens()->with('fornecedor')->get()->all();
        $this->assertSame('alfadiesel comercio - NF 6637 - R$ 1.234,56 - venc. 10/01/2027 - boleto', $item->descricao);
        $this->assertSame('ALFADIESEL COMERCIO', $item->fornecedor->nome);
        $this->assertSame('1234.56', $item->valor);
        $this->assertSame('6637', $item->nf_numero);
        $this->assertSame('boleto', $item->forma_pagamento->value);
        $this->assertSame('Conferir a entrega', $outro->descricao);
        $this->assertNull($outro->fornecedor_id);
        $this->assertSame(1, Fornecedor::count(), 'Texto livre não cria fornecedor novo');

        $this->assertCount(1, $s->anexos);
        Storage::disk('anexos')->assertExists($s->anexos->first()->caminho);

        $this->assertTrue($s->temParticipante($this->carla, 'responsavel'));
        $this->assertTrue($s->temParticipante($this->pedro, 'atribuido'));
        $this->assertTrue(Historico::where('solicitacao_id', $s->id)->where('acao', 'criada')->exists());
        Notification::assertSentTo($this->carla, SolicitacaoAtualizada::class, fn ($n) => $n->evento === 'criada');
        Notification::assertNotSentTo($this->pedro, SolicitacaoAtualizada::class);
    }

    public function test_formulario_exige_titulo_e_data_do_agendamento(): void
    {
        $this->actingAs($this->pedro);

        Volt::test('solicitacoes.form')
            ->set('agendamento', true)
            ->call('salvar')
            ->assertHasErrors(['titulo', 'prazo']);

        Volt::test('solicitacoes.form')
            ->set('titulo', 'Com data')
            ->set('agendamento', true)
            ->set('prazo', '2027-02-01')
            ->call('salvar')
            ->assertHasNoErrors();

        $this->assertSame('2027-02-01', Solicitacao::sole()->prazo->format('Y-m-d'));
        $this->assertSame(0, Solicitacao::sole()->itens()->count(), 'Pontos de verificação são opcionais, como no Ravanet');
    }

    public function test_solicitante_nao_escolhe_outra_unidade(): void
    {
        $outra = Unidade::create(['nome' => 'Dragão']);
        $this->actingAs($this->pedro);

        Volt::test('solicitacoes.form')
            ->set('titulo', 'Tentativa')
            ->set('unidade_id', (string) $outra->id)
            ->call('salvar')
            ->assertHasNoErrors();

        $this->assertSame($this->ipiranga->id, Solicitacao::sole()->unidade_id);
    }

    public function test_quem_atende_inicia_marca_itens_e_conclui(): void
    {
        $s = $this->abrir([['fornecedor' => 'A'], ['fornecedor' => 'B']]);
        [$a, $b] = $s->itens->all();

        // Solicitante não atende
        $this->actingAs($this->pedro);
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('concluir')->assertForbidden();

        // Responsável marca um item: a solicitação passa para "em andamento"
        $this->actingAs($this->carla);
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('alternarItem', $a->id);
        $this->assertTrue($a->fresh()->concluido);
        $this->assertSame($this->carla->id, $a->fresh()->concluido_por);
        $this->assertSame('em_andamento', $s->fresh()->status->value);

        // Matriz conclui: o item que faltava também fica concluído
        $this->actingAs($this->marina);
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('concluir');
        $s->refresh();
        $this->assertSame('concluida', $s->status->value);
        $this->assertSame($this->marina->id, $s->concluido_por);
        $this->assertTrue($b->fresh()->concluido);

        $this->assertEqualsCanonicalizing(
            ['criada', 'item_concluido', 'iniciada', 'concluida'],
            Historico::where('solicitacao_id', $s->id)->pluck('acao')->all()
        );
        Notification::assertSentTo($this->pedro, SolicitacaoAtualizada::class, fn ($n) => $n->evento === 'concluida');
    }

    public function test_reabrir_e_cancelar_com_motivo(): void
    {
        $s = $this->abrir();
        app(FluxoSolicitacao::class)->concluir($s, $this->marina);

        $this->actingAs($this->pedro);
        Volt::test('solicitacoes.show', ['solicitacao' => $s->fresh()])
            ->set('motivo', 'Faltou o boleto da Alfadiesel')
            ->call('reabrir')
            ->assertHasNoErrors();

        $s->refresh();
        $this->assertSame('aberta', $s->status->value);
        $this->assertNull($s->concluido_em);
        $this->assertSame('Faltou o boleto da Alfadiesel', Historico::where('acao', 'reaberta')->sole()->detalhe['motivo']);

        // Cancelar exige motivo
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('cancelar')->assertHasErrors('motivo');
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->set('motivo', 'Duplicada')->call('cancelar')->assertHasNoErrors();
        $this->assertSame('cancelada', $s->fresh()->status->value);
    }

    public function test_solicitante_edita_so_enquanto_ninguem_comecou(): void
    {
        $s = $this->abrir();
        $this->actingAs($this->pedro)->get(route('solicitacoes.edit', $s))->assertOk();

        app(FluxoSolicitacao::class)->iniciar($s, $this->marina);
        $this->actingAs($this->pedro)->get(route('solicitacoes.edit', $s))->assertForbidden();
        $this->actingAs($this->marina)->get(route('solicitacoes.edit', $s))->assertOk();
    }

    public function test_edicao_altera_inclui_e_remove_pontos_e_registra_historico(): void
    {
        $s = $this->abrir([['fornecedor' => 'ALFADIESEL', 'descricao' => 'ALFADIESEL - R$ 10,00', 'valor' => 10], ['descricao' => 'B']]);
        $this->actingAs($this->pedro);

        Volt::test('solicitacoes.form', ['solicitacao' => $s])
            ->assertSet('pontos.0.texto', 'ALFADIESEL - R$ 10,00')
            ->set('pontos.0.texto', 'ALFADIESEL - R$ 50,00')
            ->call('removerPonto', 1)
            ->set('novoPonto', 'C')
            ->call('adicionarPonto')
            ->set('requer_revisao', true)
            ->call('salvar')
            ->assertHasNoErrors();

        $s->refresh();
        $this->assertSame(['ALFADIESEL - R$ 50,00', 'C'], $s->itens()->pluck('descricao')->all());
        $this->assertSame('50.00', $s->itens()->first()->valor, 'Texto alterado: o valor é lido de novo');
        $this->assertSame('ALFADIESEL', $s->itens()->first()->fornecedor->nome);
        $this->assertTrue($s->requer_revisao);
        $this->assertContains('itens', Historico::where('acao', 'editada')->sole()->detalhe['campos']);
    }

    public function test_comentario_com_anexo_avisa_os_envolvidos(): void
    {
        $s = $this->abrir();
        $this->actingAs($this->carla);

        Volt::test('solicitacoes.show', ['solicitacao' => $s])
            ->set('mensagem', 'Boleto **vencido**, mande outro')
            ->set('arquivosComentario', [UploadedFile::fake()->create('print.png', 10, 'image/png')])
            ->call('comentar')
            ->assertHasNoErrors();

        $c = $s->comentarios()->sole();
        $this->assertSame($this->carla->id, $c->user_id);
        $this->assertSame(1, Anexo::where('comentario_id', $c->id)->count());
        Notification::assertSentTo($this->pedro, SolicitacaoAtualizada::class, fn ($n) => $n->evento === 'comentada');
        Notification::assertNotSentTo($this->carla, SolicitacaoAtualizada::class, fn ($n) => $n->evento === 'comentada');
    }

    public function test_anexo_com_extensao_proibida_e_recusado(): void
    {
        $s = $this->abrir();
        $this->actingAs($this->pedro);

        Volt::test('solicitacoes.show', ['solicitacao' => $s])
            ->set('novosAnexos', [UploadedFile::fake()->create('virus.exe', 10)])
            ->call('anexar')
            ->assertHasErrors('novosAnexos.0');
    }

    public function test_so_admin_exclui(): void
    {
        $s = $this->abrir();

        $this->actingAs($this->marina);
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('excluir')->assertForbidden();

        $this->actingAs($this->admin);
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('excluir')->assertRedirect(route('solicitacoes.index'));
        $this->assertSame(0, Solicitacao::count());
    }

    public function test_email_nao_vai_para_inativo_nem_endereco_invalido(): void
    {
        $inativo = User::factory()->create(['ativo' => false]);
        $semEmail = User::factory()->create(['email' => 'legado99@sem-email.invalid']);

        app(FluxoSolicitacao::class)->criar($this->pedro, [
            'tipo' => 'compra', 'unidade_id' => $this->ipiranga->id, 'titulo' => 'Cadeiras', 'descricao' => null, 'prazo' => null,
        ], [], responsaveis: [$inativo->id, $semEmail->id, $this->carla->id]);

        Notification::assertSentTo($this->carla, SolicitacaoAtualizada::class, fn ($n, $canais) => $canais === ['mail']);
        Notification::assertNotSentTo($inativo, SolicitacaoAtualizada::class);
        // Sem e-mail real: só o sino
        Notification::assertSentTo($semEmail, SolicitacaoAtualizada::class, fn ($n, $canais) => $canais === ['database']);
        Notification::assertNotSentTo($semEmail, SolicitacaoAtualizada::class, fn ($n, $canais) => in_array('mail', $canais, true));
    }

    public function test_email_tem_assunto_e_link_em_portugues(): void
    {
        $s = $this->abrir();
        $mail = (new SolicitacaoAtualizada($s, 'concluida', 'Marina Matriz'))->toMail($this->pedro);

        $this->assertStringStartsWith('Solicitação concluída '.$s->numero, $mail->subject);
        $this->assertSame(route('solicitacoes.show', $s), $mail->actionUrl);
        $this->assertStringContainsString('Marina Matriz concluiu', implode(' ', $mail->introLines));
    }

    public function test_adiantamento_e_um_tipo_valido(): void
    {
        $this->actingAs($this->pedro);
        Volt::test('solicitacoes.form')
            ->set('tipo', 'adiantamento')
            ->set('titulo', 'Adiantamento fornecedor de gelo')
            ->set('novoPonto', 'GELO SUL - R$ 500,00')
            ->call('salvar')
            ->assertHasNoErrors();

        $this->assertSame('adiantamento', Solicitacao::sole()->tipo->value);
        $this->assertSame('500.00', Solicitacao::sole()->itens()->sole()->valor);
    }

    public function test_com_revisao_conclusao_vai_para_revisao_e_outra_pessoa_aprova(): void
    {
        $s = $this->abrir();
        $s->update(['requer_revisao' => true]);

        // Carla (responsável) atende e conclui: vai para revisão
        $this->actingAs($this->carla);
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('concluir')->assertHasNoErrors();
        $s->refresh();
        $this->assertSame('em_revisao', $s->status->value);
        $this->assertNull($s->concluido_em);
        $this->assertTrue($s->itens()->first()->concluido);
        Notification::assertSentTo($this->pedro, SolicitacaoAtualizada::class, fn ($n) => $n->evento === 'enviada_revisao');

        // Quem mandou para revisão não aprova a si mesmo
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('concluir')->assertForbidden();

        // Quem abriu aprova
        $this->actingAs($this->pedro);
        Volt::test('solicitacoes.show', ['solicitacao' => $s])->call('concluir')->assertHasNoErrors();
        $s->refresh();
        $this->assertSame('concluida', $s->status->value);
        $this->assertNotNull($s->concluido_em);
        $this->assertSame($this->carla->id, $s->concluido_por, 'No painel, conta para quem atendeu');
        $this->assertTrue(Historico::where('acao', 'revisada')->where('user_id', $this->pedro->id)->exists());
    }

    public function test_revisor_devolve_a_solicitacao(): void
    {
        $s = $this->abrir();
        $s->update(['requer_revisao' => true]);
        app(FluxoSolicitacao::class)->concluir($s, $this->carla);

        $this->actingAs($this->marina);
        Volt::test('solicitacoes.show', ['solicitacao' => $s->fresh()])
            ->set('motivo', 'Falta o comprovante')
            ->call('reabrir')
            ->assertHasNoErrors();

        $this->assertSame('aberta', $s->fresh()->status->value);
        $this->assertNull($s->fresh()->concluido_por);
    }

    public function test_sincronizacao_preserva_as_tarefas_do_humhub_alteradas_no_portal_novo(): void
    {
        $fluxo = app(FluxoSolicitacao::class);
        $intocada = $this->abrir();
        $comentada = $this->abrir();
        $iniciada = $this->abrir();
        $nova = $this->abrir(); // criada no portal novo: não vem do HumHub
        foreach ([$intocada, $comentada, $iniciada] as $i => $s) {
            $s->forceFill(['legado_task_id' => 100 + $i])->save();
        }
        // Eventos trazidos do HumHub não contam
        DB::table('historico')->insert(['solicitacao_id' => $intocada->id, 'acao' => 'concluida', 'legado_activity_id' => 9, 'created_at' => now()]);

        $fluxo->comentar($comentada, $this->marina, 'Recebido');
        $fluxo->iniciar($iniciada, $this->marina);
        $fluxo->iniciar($nova, $this->marina);

        $this->assertSame([102], Solicitacao::alteradasNoPortal()->pluck('legado_task_id')->all());
    }

    public function test_tarefa_do_humhub_excluida_no_portal_novo_fica_registrada(): void
    {
        $legada = $this->abrir();
        $legada->forceFill(['legado_task_id' => 555])->save();
        $nova = $this->abrir();

        app(FluxoSolicitacao::class)->excluir($legada);
        app(FluxoSolicitacao::class)->excluir($nova);

        $this->assertSame([555], DB::table('legado_excluidas')->pluck('legado_task_id')->all());
    }
}
