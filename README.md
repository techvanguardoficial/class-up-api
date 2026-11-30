# 📚 Class Up API

> **Sistema de Gestão Educacional Completo** com suporte avançado a pagamentos, inscrições e relatórios financeiros.

<div align="center">

[![Laravel](https://img.shields.io/badge/Laravel-11-FF2D20?style=flat-square&logo=laravel)](https://laravel.com)
[![PHP](https://img.shields.io/badge/PHP-8.2+-777BB4?style=flat-square&logo=php)](https://www.php.net)
[![MySQL](https://img.shields.io/badge/MySQL-8.0+-00758F?style=flat-square&logo=mysql)](https://www.mysql.com)
[![License](https://img.shields.io/badge/License-MIT-green.svg?style=flat-square)](LICENSE)

[Documentação](#-documentação-da-api) • [Instalação](#-instalação-rápida) • [Postman](#-importar-postman) • [Suporte](#-suporte)

</div>

---

## ✨ Características

### 🏫 **Gestão Escolar Completa**
- ✅ Gerenciamento de turmas, salas de aula e séries
- ✅ Cadastro e acompanhamento de alunos
- ✅ Gestão de responsáveis/guardiões
- ✅ Controle de frequência e presença em tempo real
- ✅ Lançamento de notas e avaliações
- ✅ Geração de certificados digitais customizados

### 👨‍🏫 **Gestão de Instrutores**
- ✅ Cadastro completo de professores/instrutores
- ✅ Atribuição de turmas e disciplinas
- ✅ Controle de cargas horárias
- ✅ Rastreamento de qualificações

### 💳 **Sistema de Pagamentos Robusto**
- ✅ Planos de pagamento personalizados por escola
- ✅ Múltiplos métodos de pagamento (PIX, Cartão, Boleto, etc)
- ✅ Associação flexível de alunos a planos
- ✅ Pagamentos avulsos para itens extras
- ✅ Histórico completo e rastreável de transações
- ✅ Controle automático de atrasos e inadimplência
- ✅ Integração com Stripe para assinaturas

### 📊 **Relatórios Financeiros Avançados**
- ✅ Dashboard com métricas e KPIs de receita
- ✅ Análise mensal de arrecadação
- ✅ Breakdown por método de pagamento
- ✅ Breakdown por plano de pagamento
- ✅ Identificação automática de alunos com atrasos
- ✅ Filtros por período (até 24 meses)
- ✅ Exportação de dados

### 🔐 **Autenticação & Segurança**
- ✅ Autenticação via tokens JWT (Laravel Sanctum)
- ✅ Validação automática de assinatura ativa
- ✅ Suporte multi-tenant (múltiplas escolas)
- ✅ Isolamento seguro de dados por school
- ✅ Proteção contra CSRF, SQL Injection e XSS
- ✅ Rate limiting por IP

---

## 🛠️ Requisitos

| Requisito | Versão |
|-----------|--------|
| PHP | 8.2+ |
| Laravel | 11 |
| MySQL | 8.0+ |
| Composer | Latest |
| Node.js | 18+ (opcional) |

---

## ⚡ Instalação Rápida

### 1️⃣ Clone o repositório
```bash
git clone https://github.com/seu-usuario/class-up-api.git
cd class-up-api
```

### 2️⃣ Instale as dependências
```bash
composer install
```

### 3️⃣ Configure o ambiente
```bash
cp .env.example .env
php artisan key:generate
```

### 4️⃣ Configure o banco de dados
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=class_up
DB_USERNAME=root
DB_PASSWORD=
```

### 5️⃣ Execute as migrações
```bash
php artisan migrate
```

### 6️⃣ Inicie o servidor
```bash
php artisan serve
```

**API disponível em:** `http://localhost:8000/api/v1`

---

## 🐳 Instalação com Docker (Sail)

```bash
# Setup inicial
composer install
cp .env.example .env
php artisan key:generate

# Inicie com Sail
./vendor/bin/sail up -d

# Execute as migrações
./vendor/bin/sail artisan migrate
```

---

## 🔑 Configuração Essencial

### Variáveis de Ambiente

```env
# App
APP_NAME=ClassUp
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost

# Database
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=class_up
DB_USERNAME=sail
DB_PASSWORD=password

# Stripe (Pagamentos)
STRIPE_KEY=pk_test_xxxxx
STRIPE_SECRET=sk_test_xxxxx
STRIPE_WEBHOOK_SECRET=whsec_xxxxx

# WhatsApp (WAHA - https://waha.devlike.pro)
WAHA_URL=http://localhost:3000
WAHA_API_KEY=sua-chave
WAHA_WEBHOOK_URL=https://sua-api/api/v1/webhooks/waha
WAHA_WEBHOOK_EVENTS=session.status,message
WAHA_WEBHOOK_HMAC_KEY=segredo-do-webhook

# Limites de requisicao e token
SANCTUM_TOKEN_EXPIRATION=10080
RATE_LIMIT_API=60
RATE_LIMIT_AUTH=5

# Frontend (redirects de checkout e reset de senha)
FRONTEND_URL=http://localhost:3000
CORS_ALLOWED_ORIGINS=http://localhost:3000

# Mail
MAIL_MAILER=log
MAIL_FROM_ADDRESS=hello@example.com
```

### Configurar Stripe

1. Acesse [Stripe Dashboard](https://dashboard.stripe.com)
2. Vá para **Developers** → **API keys**
3. Copie suas chaves de teste
4. Configure no `.env`
5. Crie webhook em **Developers** → **Webhooks**

### Configurar WhatsApp (WAHA)

A integracao usa a [WAHA](https://waha.devlike.pro) (WhatsApp HTTP API).

1. Suba a WAHA (ex.: `docker run -it -p 3000:3000 devlikeapro/waha`)
2. Defina `WAHA_URL` e `WAHA_API_KEY` no `.env` (a chave vai no header `X-Api-Key`)
3. Defina `WAHA_WEBHOOK_URL` apontando para `POST /api/v1/webhooks/waha` desta API
4. Defina `WAHA_WEBHOOK_HMAC_KEY`: sem ela o webhook nao e autenticado

Fluxo de conexao:

| Passo | Endpoint |
|---|---|
| Criar e iniciar a sessao | `POST /api/v1/whatsapp/sessions` |
| Ler o QR code (base64) | `GET /api/v1/whatsapp/sessions/{id}/qr` |
| Codigo de pareamento (alternativa ao QR) | `POST /api/v1/whatsapp/sessions/{id}/pairing-code` |
| Consultar status / conta logada | `GET /api/v1/whatsapp/sessions/{id}` e `/me` |
| Parar sem deslogar | `POST /api/v1/whatsapp/sessions/{id}/stop` |
| Reiniciar | `POST /api/v1/whatsapp/sessions/{id}/restart` |
| Desconectar o aparelho | `POST /api/v1/whatsapp/sessions/{id}/logout` |
| Excluir a sessao | `DELETE /api/v1/whatsapp/sessions/{id}` |
| Enviar texto | `POST /api/v1/whatsapp/sessions/{id}/send-text` |
| Enviar imagem | `POST /api/v1/whatsapp/sessions/{id}/send-image` |
| Enviar arquivo | `POST /api/v1/whatsapp/sessions/{id}/send-file` |
| Checar se o numero tem WhatsApp | `GET /api/v1/whatsapp/sessions/{id}/check-number?phone=` |

O QR expira rapido (60s o primeiro, 20s os seguintes): a cada status
`SCAN_QR_CODE` busque um novo. Status possiveis da sessao: `STOPPED`,
`STARTING`, `SCAN_QR_CODE`, `WORKING`, `FAILED`.

Envio aceita `phone` (a API resolve o `chatId` na WAHA, respeitando o nono
digito) ou `chat_id` direto (`5511988887777@c.us`). Sessao fora de `WORKING`
responde 409 `SESSION_NOT_WORKING`; falha da WAHA responde 502 `WAHA_ERROR`.

---

## 📚 Documentação da API

### Base URL
```
http://localhost/api/v1
```

### Autenticação
Todos os endpoints (exceto login/register) requerem:

```bash
Authorization: Bearer {seu_token_aqui}
Content-Type: application/json
```

> **Listagens sao paginadas.** Todas as colecoes respondem no formato do
> paginator do Laravel (`data`, `total`, `per_page`, ...) e aceitam
> `?per_page=` (maximo 100). A ficha do aluno (`GET /students/{id}`) traz
> apenas responsaveis e plano; historico vem dos sub-recursos
> `/students/{id}/enrollments`, `/payments`, `/attendances` e `/grades`.

### 🎯 Principais Endpoints

#### Autenticação
```bash
POST   /login                    # Login do usuário
POST   /register                 # Registrar novo usuário
POST   /logout                   # Logout
GET    /me                       # Dados do usuário autenticado
```

#### Alunos
```bash
GET    /students                 # Listar alunos
POST   /students                 # Criar aluno
GET    /students/{id}            # Ver aluno
PUT    /students/{id}            # Editar aluno
DELETE /students/{id}            # Deletar aluno
```

#### Turmas & Salas
```bash
GET    /classrooms               # Listar turmas
POST   /classrooms               # Criar turma
PUT    /classrooms/{id}          # Editar turma
DELETE /classrooms/{id}          # Deletar turma
```

#### Instrutores
```bash
GET    /instructors              # Listar instrutores
POST   /instructors              # Criar instrutor
PUT    /instructors/{id}         # Editar instrutor
DELETE /instructors/{id}         # Deletar instrutor
```

#### Planos de Pagamento
```bash
GET    /school-payment-plans     # Listar planos
POST   /school-payment-plans     # Criar plano
PUT    /school-payment-plans/{id} # Editar plano
DELETE /school-payment-plans/{id} # Deletar plano
```

#### Pagamentos
```bash
GET    /payments                 # Listar pagamentos (com filtros)
POST   /payments                 # Registrar novo pagamento
GET    /payments/{id}            # Ver detalhes do pagamento
PUT    /payments/{id}            # Editar pagamento
POST   /payments/{id}/mark-as-paid # Marcar como pago
DELETE /payments/{id}            # Cancelar pagamento
```

#### Financeiro
```bash
GET    /finance/summary          # Resumo financeiro completo
```

---

## 📖 Exemplos de Uso

### Login
```bash
curl -X POST http://localhost/api/v1/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "user@example.com",
    "password": "password123"
  }'
```

**Resposta:**
```json
{
  "token": "1|abc123xyz789",
  "user": {
    "id": 1,
    "name": "João Silva",
    "email": "joao@example.com",
    "school_id": 1
  }
}
```

### Criar Aluno
```bash
curl -X POST http://localhost/api/v1/students \
  -H "Authorization: Bearer {token}" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Maria Santos",
    "email": "maria@example.com",
    "phone": "11999999999",
    "date_of_birth": "2010-05-15"
  }'
```

### Listar Pagamentos com Filtros
```bash
curl -X GET "http://localhost/api/v1/payments?status=pending&from_date=2024-01-01&to_date=2024-12-31" \
  -H "Authorization: Bearer {token}"
```

### Resumo Financeiro
```bash
curl -X GET "http://localhost/api/v1/finance/summary?months=6" \
  -H "Authorization: Bearer {token}"
```

**Resposta:**
```json
{
  "currency": "BRL",
  "total_revenue": 15000.00,
  "total_overdue": 2500.00,
  "total_pending": 3200.00,
  "students_with_late_pay": 5,
  "monthly": [...],
  "by_method": [...],
  "by_plan": [...]
}
```

---

## 📂 Estrutura do Projeto

```
class-up-api/
├── app/
│   ├── Http/
│   │   ├── Controllers/Api/     # Controladores REST
│   │   └── Middleware/          # Middlewares customizados
│   ├── Models/                  # Modelos Eloquent ORM
│   └── Traits/                  # Traits reutilizáveis
├── database/
│   ├── migrations/              # Migrações do banco de dados
│   └── seeders/                 # Seeds para dados iniciais
├── routes/
│   └── api.php                  # Definição de rotas da API
├── tests/                       # Testes automatizados
├── class_up_api_postman_collection.json # Coleção Postman
└── README.md                    # Esta documentação
```

---

## 👥 Cadastro, convites e verificacao de e-mail

Tres caminhos de entrada:

**1. Auto-cadastro (funil de teste gratuito)** - `POST /api/v1/register` com
`school_name` (e `school_type_id` opcional) cria a escola e seu admin.

**2. Convite** - `POST /api/v1/register` com `invite_code`: convite emitido
pelo admin (define o papel) ou o codigo da propria escola (responsavel).

**3. Linha de comando** - para a primeira escola de uma instalacao:

```bash
# primeira escola da instalacao (cria escola + admin ja verificado)
php artisan school:create --name="Colegio Central" --admin-email=diretor@exemplo.com \
    --admin-name=Ana --admin-last-name=Souza
```

| Acao | Endpoint |
|---|---|
| Admin emite convite (`role` admin ou user) | `POST /api/v1/invites` |
| Listar / revogar convites | `GET /api/v1/invites`, `DELETE /api/v1/invites/{id}` |
| Cadastro com convite | `POST /api/v1/register` (campo `invite_code`) |
| Reenviar confirmacao de e-mail | `POST /api/v1/email/verification-notification` |
| Confirmar e-mail (link assinado) | `GET /api/v1/email/verify/{id}/{hash}` |

O `invite_code` aceita um convite emitido (`school_invites`, que define o
papel, pode ter e-mail fixo, validade e numero de usos) ou o codigo da
propria escola, que continua valendo como convite de responsavel.

Enquanto o e-mail nao for confirmado, os recursos respondem **403** com
`EMAIL_NOT_VERIFIED`; `/me`, `/logout` e o reenvio continuam acessiveis.
Em ambiente sem envio de e-mail configurado, desligue a trava com
`AUTH_REQUIRE_EMAIL_VERIFICATION=false` - caso contrario ninguem entra.

---

## 🛰️ Tempo real (Reverb)

```bash
php artisan reverb:start
```

Canal privado por escola: `private-school.{school_id}`, autorizado apenas
para usuarios daquele tenant (`routes/channels.php`). O frontend autentica em
`POST /api/broadcasting/auth` com o token do Sanctum.

Evento publicado hoje: `attendance.recorded`, a cada presenca registrada ou
alterada, com aluno, aula, status e data - base do painel de presenca ao vivo.

---

## 🧾 Planos e limites de uso

As rotas declaram a feature exigida (ex.: `validate.subscription:gerenciar_notas`)
e o plano define quais features libera e com qual limite mensal
(`feature_plans.limit`, nulo = ilimitado). O consumo fica em `feature_usage`;
emitir certificado conta no mes corrente.

A checagem e **falha-aberta**: plano que nao declara nenhuma feature libera
tudo, para nao bloquear quem assinou antes do catalogo existir. Respostas:
`FEATURE_UNAVAILABLE` (nao incluida no plano) e `FEATURE_LIMIT_EXCEEDED`
(limite do mes atingido).

Reconciliacao com o Stripe (rede de seguranca para webhook perdido), agendada
as 03:30:

```bash
php artisan subscriptions:reconcile --dry-run
```

---

## 🔔 Cobranca em atraso automatica

Aviso diario de mensalidade vencida, enviado por WhatsApp (WAHA) para os
responsaveis do aluno.

```bash
# agendado automaticamente as 09:00 (BILLING_REMINDER_TIME)
php artisan schedule:work          # ou o cron do servidor chamando schedule:run

# execucoes manuais
php artisan payments:remind-overdue --dry-run        # lista sem enviar
php artisan payments:remind-overdue --sync           # envia na hora
php artisan payments:remind-overdue --school=1       # uma escola
php artisan payments:remind-overdue --all-days       # todo atraso, nao so os dias configurados
```

O comando marca como `late` os pagamentos pendentes vencidos, seleciona os
que estao nos dias de atraso configurados (`BILLING_REMINDER_DAYS`, por
padrao 1, 5 e 15 dias) e enfileira um job por pagamento. Cada tentativa fica
em `payment_reminders` com status `sent`, `failed` ou `skipped` e o motivo,
o que tambem impede reenvio dentro de `BILLING_REMINDER_RESEND_DAYS`.

Pagamentos quitados nunca sao avisados, e escola sem sessao de WhatsApp
conectada gera registro `skipped` com o motivo.

Quando nenhum responsavel do aluno tem telefone cadastrado, o aviso vai para
o telefone da escola (`schools.phone`) com um texto interno, para que alguem
faca a cobranca manualmente - o registro fica com `recipient = school` e o
motivo do fallback no campo `error`. Desligue com
`BILLING_REMINDER_FALLBACK_SCHOOL=false`; sem telefone na escola, o registro
volta a ser apenas `skipped`.

Envio e consulta manuais:

| Acao | Endpoint |
|---|---|
| Enviar o aviso agora | `POST /api/v1/payments/{id}/send-reminder` |
| Historico de avisos | `GET /api/v1/payments/{id}/reminders` |

Telefone do responsavel (origem do envio):

| Acao | Endpoint |
|---|---|
| Responsaveis sem telefone (admin) | `GET /api/v1/guardians/missing-phone` |
| Cadastrar telefone de um responsavel (admin) | `PUT /api/v1/guardians/{id}/phone` |
| Responsavel cadastra o proprio telefone | `PUT /api/v1/guardians/me/phone` |

O telefone e salvo apenas com digitos e, se a escola tiver sessao de WhatsApp
conectada, a resposta informa em `whatsapp.exists` se o numero tem WhatsApp -
sem nunca bloquear o cadastro.

A fila precisa de um worker: `php artisan queue:work` (ou `--sync` no comando
para enviar sem fila).

---

## 📮 Importar Postman

1. Abra o **Postman**
2. Clique em **Import**
3. Selecione: `class_up_api_postman_collection.json`
4. Configure as variáveis de ambiente:
   - `base_url`: `http://localhost`
   - `token`: Seu token de autenticação

Todos os 96+ endpoints estarão prontos para testar! 🚀

---

## 🔒 Segurança

| Aspecto | Implementação |
|---------|---------------|
| **Autenticação** | Laravel Sanctum (JWT tokens) |
| **Rate Limiting** | Configurado por IP |
| **CORS** | Configurado para sua frontend |
| **SQL Injection** | Eloquent ORM previne automaticamente |
| **XSS** | Proteção automática do Laravel |
| **CSRF** | Token CSRF em todas as requisições |
| **Validação** | Todos os inputs são validados |

---

## 📝 Estrutura de Resposta

### ✅ Sucesso (200)
```json
{
  "data": {
    "id": 1,
    "name": "João Silva",
    "email": "joao@example.com"
  }
}
```

### ❌ Erro (400/422/500)
```json
{
  "error": "Descrição do erro",
  "code": "ERROR_CODE",
  "message": "Detalhes adicionais"
}
```

---

## 🤝 Contribuindo

1. Faça um **Fork** do projeto
2. Crie uma branch (`git checkout -b feature/NovaFuncionalidade`)
3. Commit suas mudanças (`git commit -m 'Add: Nova funcionalidade'`)
4. Push para a branch (`git push origin feature/NovaFuncionalidade`)
5. Abra um **Pull Request**

---

## 📞 Suporte

- 📧 **Email**: support@classup.com
- 🐛 **Issues**: [GitHub Issues](https://github.com/seu-usuario/class-up-api/issues)
- 📖 **Wiki**: [Documentação Completa](https://github.com/seu-usuario/class-up-api/wiki)

---

## 📄 Licença

Este projeto está licenciado sob a **Licença MIT** - veja o arquivo [LICENSE](LICENSE) para detalhes completos.

---

## 👨‍💻 Autores

- **Class Up Team** - Desenvolvimento e manutenção

---

## 🙌 Agradecimentos

- [Laravel Community](https://laravel.com)
- [Stripe](https://stripe.com) por integração de pagamentos
- Todos os contribuidores e usuários

---

<div align="center">

**Made with ❤️ by Class Up Team**

[⬆ voltar ao topo](#-class-up-api)

</div>
