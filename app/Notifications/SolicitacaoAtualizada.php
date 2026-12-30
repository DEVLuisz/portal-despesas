<?php

namespace App\Notifications;

use App\Models\Solicitacao;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Aviso a quem está envolvido numa solicitação (nova, iniciada, concluída, reaberta, cancelada, comentário):
 *  - no sino do portal (canal database, gravado na hora por FluxoSolicitacao::notificar);
 *  - por e-mail, pela fila (tabela jobs), só depois que a transação foi gravada.
 */
class SolicitacaoAtualizada extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** Segundos entre as tentativas, caso o SMTP esteja fora. */
    public array $backoff = [60, 300, 900, 3600];

    private const ASSUNTO = [
        'criada' => 'Nova solicitação',
        'iniciada' => 'Solicitação em andamento',
        'enviada_revisao' => 'Solicitação aguardando revisão',
        'concluida' => 'Solicitação concluída',
        'reaberta' => 'Solicitação reaberta',
        'cancelada' => 'Solicitação cancelada',
        'comentada' => 'Novo comentário',
    ];

    public function __construct(
        public Solicitacao $solicitacao,
        public string $evento,
        public string $autor,
        public ?string $texto = null,
        public ?int $autorId = null,
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** O que aconteceu, numa frase (e-mail e sino). */
    public function frase(): string
    {
        return match ($this->evento) {
            'criada' => "{$this->autor} abriu uma solicitação e incluiu você.",
            'iniciada' => "{$this->autor} iniciou o atendimento.",
            'enviada_revisao' => "{$this->autor} concluiu o atendimento e enviou a solicitação para revisão.",
            'concluida' => "{$this->autor} concluiu a solicitação ({$this->solicitacao->tipo->significadoConclusao()}).",
            'reaberta' => "{$this->autor} reabriu a solicitação.",
            'cancelada' => "{$this->autor} cancelou a solicitação.",
            'comentada' => "{$this->autor} comentou:",
            default => "{$this->autor} atualizou a solicitação.",
        };
    }

    /** Gravado na tabela notifications (sino). 'solicitacao' vai como texto para a busca por JSON funcionar igual no SQLite e no PostgreSQL. */
    public function toDatabase(object $notifiable): array
    {
        $s = $this->solicitacao->loadMissing('unidade:id,nome');

        return [
            'solicitacao' => (string) $s->id,
            'numero' => $s->numero,
            'titulo' => Str::limit($s->titulo, 120),
            'unidade' => $s->unidade?->nome,
            'evento' => $this->evento,
            'autor' => $this->autor,
            'autor_id' => $this->autorId,
            'frase' => $this->frase(),
            'texto' => $this->texto !== null && trim($this->texto) !== ''
                ? Str::limit(preg_replace('/\s+/', ' ', trim($this->texto)), 160) : null,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $s = $this->solicitacao->loadMissing('unidade:id,nome');
        $assunto = self::ASSUNTO[$this->evento] ?? 'Solicitação atualizada';
        $frase = $this->frase();

        $mail = (new MailMessage)
            ->subject("{$assunto} {$s->numero}: ".Str::limit($s->titulo, 80))
            ->greeting("Olá, ".Str::before($notifiable->name, ' ').'!')
            ->line("**{$s->numero} · {$s->titulo}**")
            ->line("{$s->unidade->nome} · {$s->tipo->label()}")
            ->line($frase);

        if ($this->texto !== null && trim($this->texto) !== '') {
            $mail->line('> '.Str::limit(preg_replace('/\s+/', ' ', trim($this->texto)), 600));
        }

        return $mail
            ->action('Abrir a solicitação', route('solicitacoes.show', $s))
            ->salutation('Portal de Despesas e Compras · Rede Ravanello');
    }
}
