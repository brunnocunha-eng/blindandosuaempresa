# GM Checkout · Como Blindar sua Empresa em 2027

Plugin WordPress que dá vida ao checkout da LP `LP_Como_Blindar_sua_Empresa_em_2027.html`.
É o mesmo modelo do checkout do Fórum Novo Mercado (repositório `GM-Consultoria/forum-novo-mercado-2026.1`), adaptado para WordPress e para um ingresso único.

## Como funciona

```
LP (seção #ingresso)  ──►  /wp-json/gm-checkout/v1/*  ──►  Asaas (cliente + cobrança)
        ▲                          │                               │
        └──── ?pedido=…&t=… ◄──────┴──── webhook / consulta ◄──────┘
```

1. A pessoa preenche nome, e-mail, CPF (validado pelos dígitos), WhatsApp, empresa, cargo e faturamento.
2. Escolhe a quantidade (no card de preço), aplica um cupom (um por pedido) e a forma de pagamento: **cartão em até 3x sem juros** ou **PIX**.
3. O servidor recalcula tudo (preço, cupom, parcelas, vagas), cria o pedido, o cliente e a cobrança no Asaas e manda a pessoa para a fatura.
4. Depois de pagar, o Asaas devolve a pessoa para a LP com `?pedido=CÓDIGO&t=TOKEN#ingresso`. A seção mostra o status e, quando confirmado, os códigos dos ingressos.
5. A confirmação chega pelo **webhook** do Asaas. Se o webhook atrasar, a própria página de status consulta o Asaas (plano B, igual ao Fórum).

## O que vem junto

| Recurso | Detalhe |
|---|---|
| Pedidos e ingressos | Código `BLD27-XXXXXXXX`, um ingresso `TKT-…` por pessoa, emitidos só após o pagamento |
| Cupons | Percentual ou valor fixo por ingresso, limite de usos, validade, ativar/desativar. Cupom de 100% gera cortesia sem cobrança. Link com cupom: `?coupon=CODIGO#ingresso` |
| Leads | Captura 3 s depois que o e-mail é digitado (como no Fórum), com UTMs; aviso ao comercial no primeiro contato |
| E-mails | Confirmação ao comprador, aviso de venda e de novo lead ao comercial, recuperação de lead (2h) e lembrete de pagamento pendente (24h) |
| Painel | Visão geral, pedidos (com detalhe, histórico, reenvio de e-mail, consulta ao Asaas, cancelamento), leads, cupons, configurações e exportação CSV |
| Rastreamento | `view_content`, `initiate_checkout`, `add_payment_info` e `purchase` no `dataLayer` (mesmos nomes do Fórum, para o GTM/Meta Pixel) |
| Proteções | Preço sempre calculado no servidor, token no webhook, token de acesso na página de status, confirmação atômica (sem ingresso em dobro), reaproveitamento de cobrança em clique duplo, limite de tentativas por IP, retorno só para domínios autorizados |

## Instalação

### 1. Plugin
Compacte a pasta `gm-checkout-blindar` (ou use o `.zip` gerado) e envie em **Plugins → Adicionar novo → Enviar plugin**. Ative.
Requisitos: WordPress 6.2+, PHP 7.4+, site em HTTPS e envio de e-mail funcionando (plugin de SMTP).

### 2. Chave do Asaas (no `wp-config.php`)
```php
define( 'GMCK_ASAAS_API_KEY', '$aact_hmlg_...' );   // sandbox para testar; depois troque pela $aact_prod_...
define( 'GMCK_ASAAS_WEBHOOK_TOKEN', 'cole-aqui-um-token-longo-e-aleatorio' ); // opcional: senão o plugin gera um
```
**Use aspas simples.** A chave começa com `$` e, com aspas duplas, o PHP a apaga. O ambiente (sandbox/produção) é detectado pelo prefixo da chave.

### 3. Configurações (Checkout Blindar → Configurações)
- **URL da LP** (ex.: `https://www.gomesdematos.com.br/blindar-2027/`).
- **Local, data e horário** do evento (hoje com `[LOCAL]`/`[DATA]` na LP e nos e-mails) e início/fim para o botão "Adicionar à agenda".
- **Preço**, **capacidade**, **máximo por pedido**, **parcelas sem juros** (padrão 3) e data de encerramento.
- **E-mails do comercial** e, se quiser, a **recuperação automática** (desligada por padrão).

### 4. Asaas
- **Webhook:** Integrações → Webhooks → Adicionar. URL e token aparecem em *Checkout Blindar → Visão geral*. API v3, envio sequencial, eventos de cobrança.
- **Domínio:** o Asaas só redireciona de volta (`successUrl`) para o domínio cadastrado em *Minha conta → Informações comerciais*. Cadastre o domínio da LP.
- Botão **Testar conexão com o Asaas** na Visão geral confirma a chave.

### 5. LP
Publique o HTML da LP como antes (Elementor/HTML). O checkout já está dentro dele e encontra a API sozinho quando a página roda no mesmo WordPress.
Se a LP rodar em outro domínio, preencha `data-api="https://SEU-WP/wp-json/gm-checkout/v1"` no `<form data-gm-checkout>` e inclua o domínio em *Domínios extras autorizados*.

### 6. Teste antes de virar a chave
1. Com a chave sandbox, faça um pedido em cartão 3x e outro em PIX (o painel sandbox do Asaas permite confirmar o pagamento).
2. Confira: status confirmado na LP, e-mail recebido, pedido "Pago" no painel, ingressos emitidos.
3. Troque a chave pela de produção no `wp-config.php`.

## API (`/wp-json/gm-checkout/v1`)

| Rota | Uso |
|---|---|
| `GET /config` | preço, vagas, limites, vendas abertas |
| `POST /coupon` | valida cupom |
| `POST /lead` | captura parcial do formulário |
| `POST /checkout` | cria pedido + cobrança e devolve `checkoutUrl` |
| `GET /order?code=&t=` | status do pedido (com consulta ao Asaas) |
| `POST /webhook` | eventos do Asaas (header `asaas-access-token`) |

Filtros: `gmck_client_ip` (IP real atrás de Cloudflare/proxy), `gmck_rate_limit_enabled`, `gmck_asaas_base_url`.
Ações: `gmck_order_paid`, `gmck_order_refunded` (para integrar com CRM, WhatsApp etc.).

## Diferenças em relação ao checkout do Fórum

- Um único tipo de ingresso (sem STARTER/VIP/EXCLUSIF e sem lotes); preço e limites vêm das configurações.
- Parcelamento **sem juros** (até 3x, configurável), enviado ao Asaas como `installmentCount + totalValue`.
- Pagamento na mesma aba (o Fórum abre nova aba, que alguns navegadores bloqueiam).
- Página de status protegida por token (o Fórum expõe o pedido só pelo código).
- Chave do Asaas apenas em configuração, nunca no código.
- Estornos feitos no painel do Asaas; o webhook atualiza o pedido e cancela os ingressos.

## Testes

```bash
php wordpress/tests/test-rules.php   # regras de CPF, telefone, cupom, preço e parcelas
```
