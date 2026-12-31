# Carteira Digital P2P - Desafio Técnico Sênior

MVP de uma carteira digital P2P onde usuários podem enviar e receber dinheiro de forma segura. Desenvolvido com Laravel 10 (Backend) e Vue.js 3 (Frontend).

## Links de Deploy

- **Frontend (Aplicação):** [https://fintech-wallet-challenge.vercel.app/]
- **Backend (API):** [https://fintech-wallet-challenge-production-9186.up.railway.app/]

### Credenciais para Teste
- **E-mail:** user1@example.com
- **Senha:** password

- **E-mail:** user2@example.com
- **Senha:** password

- **E-mail:** user3@example.com
- **Senha:** password

---

## Decisões Técnicas e Arquitetura

Como Desenvolvedor, priorizei a simplicidade, segurança e a manutenção do código, evitando over-engineering:

### Backend (Laravel)
- **Service Layer Pattern:** A lógica de transferência foi isolada no `TransferService`, mantendo o `TransferController` limpo e responsável apenas por orquestrar a requisição HTTP.
- **Transações Atômicas (DB::transaction):** Implementado na transferência para garantir que débito e crédito ocorram juntos. Se houver falha, ocorre o rollback automático, evitando inconsistências financeiras.
- **Form Requests:** Utilizados para validação de dados de entrada (`TransferRequest`), garantindo fail-fast antes da lógica de negócio.
- **API Resources:** Utilizado `TransactionResource` para padronizar o payload de resposta da API e ocultar dados sensíveis do banco.
- **Autenticação:** Implementada com Laravel Sanctum.

### Frontend (Vue.js 3)
- **Composition API:** Utilizada para melhor organização e reuso de lógica nos componentes.
- **Gerenciamento de Estado (Pinia):** Criação do `authStore` para centralizar dados do usuário, saldo da carteira e token de autenticação, evitando prop-drilling.
- **Axios Interceptors:** Configurados para injetar automaticamente o token Bearer nas requisições e tratar erros globais (ex: redirecionar para login no erro 401).
- **Feedback Visual:** Implementação de estados de `loading` em botões e exibição de saldo para evitar cliques duplos e melhorar a UX.

---

## Como rodar o projeto localmente

### Pré-requisitos
- Docker e Docker Compose (Recomendado)
- Node.js 20+ (Para rodar o frontend localmente)

## Como rodar o projeto localmente

A infraestrutura local foi construída para ser "Plug and Play". O Docker Compose cuidará da instalação das dependências do PHP (Composer) e do Node (NPM) automaticamente na primeira execução.

### Pré-requisitos
- Docker e Docker Compose instalados.
- Nenhuma instalação local de PHP ou Node é necessária.

### Passo a Passo

1. Clone o repositório e acesse a pasta:
```bash
git clone https://github.com/rodriguestg/fintech-wallet-challenge.git
cd fintech-wallet-challenge

Suba os containers em segundo plano:

docker-compose up -d --build

AVISO IMPORTANTE SOBRE O PRIMEIRO CARREGAMENTO:
Como é a primeira execução, os containers irão baixar as dependências do Laravel (vendor) e do Vue (node_modules) automaticamente. Isso pode levar de 1 a 3 minutos.

Para acompanhar o progresso da API e saber quando ela está pronta, rode:

docker-compose logs -f

(Aguarde até ver a mensagem "Server running on [http://0.0.0.0:8000]". Pressione Ctrl+C para sair do log).

Com a API rodando, execute as migrations e popule o banco de dados com os usuários de teste:

docker-compose exec app php artisan migrate:refresh --seed

Acessos Locais

Frontend: http://localhost:5173
Backend (API): http://localhost:8000

```
---

## Testes Automatizados

O backend possui testes de Feature cobrindo as regras de negócio (Transferências, Autenticação e Filtros de Histórico).

Os testes usam um MySQL 8 próprio, definido em `docker-compose.test.yml`, com dados só em memória e sem acesso ao banco de desenvolvimento:

```bash
docker compose -f docker-compose.test.yml run --rm --build test

# Remover o ambiente de testes
docker compose -f docker-compose.test.yml down -v
```

Não use `docker-compose exec app php artisan test`: o container `app` só tem acesso ao banco de desenvolvimento. Se isso acontecer, o nome do banco fixado no `phpunit.xml` e a trava `TestDatabaseGuard` impedem que ele seja apagado.

## Concorrência e integridade

### O problema

A primeira versão lia o saldo **fora** da transação e sem lock. Com saldo de R$ 100, duas transferências simultâneas de R$ 100 liam "100", as duas eram aprovadas e o remetente terminava com R$ -100. `DB::transaction` sozinho não evita isso: ele garante que tudo seja gravado ou nada, mas não impede que duas transações decidam com base no mesmo saldo.

### A solução

Em `TransferService`, dentro de uma única transação:

1. **Trava as duas carteiras** com `SELECT ... FOR UPDATE`, uma a uma, pela chave primária e em ordem crescente de `id`. Em transferências cruzadas (A→B e B→A), as duas disputam primeiro a mesma linha, então uma espera a outra em vez de gerar deadlock.
2. **Só então verifica o saldo.** Ninguém mais pode alterá-lo até o commit.
3. **Grava saldos e lançamentos.** Qualquer falha desfaz tudo.
4. **Tenta até 3 vezes em caso de deadlock**, relendo os saldos a cada tentativa.

Outras garantias:

- **Dinheiro sem float:** valores são strings decimais, calculados com `bcmath` e gravados em `DECIMAL(15,2)`. A API aceita no máximo duas casas.
- **Uma carteira por usuário:** índice único em `wallets.user_id`. Se já houver duplicatas, a migration aborta, lista os `user_id` e não altera nada.
- **Erros:** regras de negócio retornam 422 com mensagem clara. Falhas inesperadas vão para o log e retornam um 500 genérico.
- **Privacidade:** a resposta não informa o saldo do destinatário.

### Como os testes provam

`TransferConcurrencyTest` usa dois processos PHP com conexões próprias e dados confirmados no banco. O teste segura o lock das carteiras até o MySQL informar que os dois processos estão esperando e só então o libera. A disputa acontece em toda execução, sem depender de `sleep`.

### Trade-offs do lock pessimista

- **A favor:** é simples de entender, e a decisão é sempre tomada com o saldo atual. Com disputa, as transferências esperam na fila em vez de falhar e exigir nova tentativa, como no lock otimista.
- **Contra:** transferências que envolvem a mesma carteira são processadas uma por vez. Uma conta muito movimentada, como a de um lojista, viraria gargalo.
- **Cuidado:** o lock dura até o commit. Por isso, nenhuma chamada externa deve entrar nessa transação.

### O que ficou de fora

- **Chave de idempotência:** se o cliente repetir a requisição após um timeout, a transferência acontece duas vezes. O lock não resolve isso, pois são duas requisições válidas.
- **Histórico financeiro:** `onDelete('cascade')` apaga as transações quando um usuário é excluído. O ideal é `restrict` ou exclusão lógica.
- **Cadastro atômico:** usuário e carteira são criados sem transação. Uma falha entre os dois deixa um usuário sem carteira, e transferências com ele retornam 422.
- **Saldo negativo no banco:** a regra está só na aplicação. Um `CHECK (balance >= 0)` seria uma segunda barreira.

---

## Navegação e Rotas (Frontend)

A aplicação é uma Single Page Application (SPA) e utiliza o Vue Router para o gerenciamento de rotas no lado do cliente. As rotas estão divididas rigorosamente entre áreas públicas (`/login`, `/register`) e áreas protegidas (`/dashboard`, `/transfer`, `/history`), controladas por *Navigation Guards*.

**Tratamento de Erros (Página 404):**
Caso você acesse uma URL inexistente, digite um caminho inválido ou enfrente uma tela de erro 404, **retorne à página inicial** acessando a raiz do domínio (`/`). O sistema de rotas interceptará o acesso e redirecionará você automaticamente para o Dashboard (se estiver autenticado) ou para a tela de Login (se a sessão estiver vazia).

**Boas Práticas de Segurança (Logout):**
Ao finalizar seus testes na plataforma, **sempre clique no botão de Logout**. Esta ação é fundamental para:
1. Invalidar o token Bearer (Sanctum) ativo no Backend.
2. Limpar os dados e o token no Frontend.
3. Garantir que o próximo teste inicie com um estado limpo e seguro.

---