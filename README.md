# 🧾 Portal de Despesas e Compras

Portal interno do Grupo Ravanello onde as unidades enviam boletos, notas e pedidos de compra, e a Matriz acompanha tudo até o pagamento.

Ele substituiu a intranet antiga da empresa, feita em HumHub, em que cada despesa era uma tarefa genérica com PDFs anexados. O portal novo foi construído do zero em Laravel e **trouxe todo o histórico junto**.

![Laravel](https://img.shields.io/badge/Laravel_12-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![Livewire](https://img.shields.io/badge/Livewire_4-4E56A6?style=flat-square&logo=livewire&logoColor=white)
![Tailwind](https://img.shields.io/badge/Tailwind_4-06B6D4?style=flat-square&logo=tailwindcss&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL_18-4169E1?style=flat-square&logo=postgresql&logoColor=white)

> Esta é uma cópia limpa do sistema em produção: sem dados, senhas ou configurações do servidor. Os nomes de pessoas e fornecedores nos testes são fictícios.

## O que ele faz

- **Solicitações** de três tipos: despesa/boleto, adiantamento a fornecedor e compra. Cada uma tem itens, anexos, responsáveis e comentários.
- **Fluxo com histórico:** aberta → em andamento → (em revisão) → concluída ou cancelada, com opção de reabrir. Cada passo registra quem fez e quando.
- **Perfis:** o solicitante vê a própria unidade e as solicitações de que participa; matriz e financeiro veem todas as unidades; o admin também cuida dos cadastros.
- **Tela inicial** com as unidades e as pendências de quem entrou.
- **Painel** com os números do mês, por unidade, dos últimos 12 meses e as pendências por responsável.
- **Notificações** no sino do portal e, opcionalmente, por e-mail, pela fila.
- **Administração** de usuários, unidades, fornecedores e centros de custo, com opção de juntar cadastros duplicados.
- Tema claro/escuro, menu no topo ou na lateral e foto de perfil.

## Como foi construído

1. **Levantamento.** Análise do banco e do uso real do HumHub para entender o fluxo e definir o modelo novo.
2. **Migração dos dados.** O comando `legado:importar` lê o banco antigo e grava no PostgreSQL. Ele pode rodar várias vezes sem duplicar nada, porque cada registro guarda o ID de origem.
3. **Login sem troca de senha.** As pessoas entraram com a mesma senha de antes. O portal valida o hash do HumHub e, no primeiro acesso, regrava a senha em bcrypt.
4. **Texto livre virou dado.** Os itens antigos eram frases como `ALFADIESEL - NF 4158 - REVENDA - R$ 3.460,00 - VENCIMENTO - 06-07-2026`. Um extrator separa fornecedor, NF, centro de custo, valor e vencimento e, na dúvida, deixa o campo vazio.
5. **Convivência.** Os dois portais rodaram juntos, com sincronização do antigo para o novo, para a Matriz testar com dados reais. O importador não sobrescreve o que já foi alterado no portal novo.
6. **Virada.** Em dezembro de 2026 o portal entrou em produção em um servidor Windows, com Apache, PHP 8.4 por FastCGI, PostgreSQL e HTTPS.

### Números da migração

| Dado | Quantidade |
|---|---:|
| Solicitações | 7.855 |
| Anexos | 29.016 (13,5 GB) |
| Itens | cerca de 23.500 |
| Eventos de histórico | cerca de 25 mil |

## Segurança

- Anexos e fotos ficam fora da pasta pública e só são servidos a quem está logado; nos anexos, a permissão é conferida a cada acesso.
- As regras de quem pode fazer o quê ficam em um só lugar, a `SolicitacaoPolicy`.
- O texto dos comentários e descrições aceita Markdown, com o HTML escapado.
- Não há cadastro público, e usuários inativos não entram.

## Como rodar

Requisitos: PHP 8.4, Composer, Node.js e PostgreSQL.

```bash
composer install
npm install
cp .env.example .env        # preencha o banco
php artisan key:generate
php artisan migrate
npm run build
php artisan serve           # http://localhost:8000
php artisan queue:work      # em outro terminal, para os e-mails
```

Para criar o primeiro acesso, use `php artisan tinker`:

```php
App\Models\User::factory()->create(['username' => 'admin', 'perfil' => 'admin', 'password' => 'escolha-uma-senha']);
```

Testes, em SQLite na memória: `php artisan test`.

Para importar de um HumHub, preencha as variáveis `LEGACY_*` no `.env`, ajuste `config/legado.php` e rode `php artisan legado:importar`.

## Estrutura

```
app/
  Auth/LegadoUserProvider.php          login por e-mail ou usuário, com a senha antiga
  Console/Commands/                    importação do HumHub e estruturação dos itens
  Policies/SolicitacaoPolicy.php       permissões
  Services/FluxoSolicitacao.php        todas as ações, com histórico e notificações
  Support/ExtratorItemLegado.php       texto livre → campos
config/legado.php                      mapeamento do sistema antigo para o novo
database/migrations/                   estrutura do banco
resources/views/livewire/              telas (Livewire + Volt + Flux UI)
tests/                                 testes de fluxo, permissões, login e extração
```

---

Feito por [Luís Felipe](https://github.com/DEVLuisz).
