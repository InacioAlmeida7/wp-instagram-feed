# WP Instagram Feed

> **Autor:** Inácio Almeida ([@InacioAlmeida7](https://github.com/InacioAlmeida7)) · **Licença:** GPL-2.0-or-later

Plugin WordPress completo e autônomo para exibição de feeds, stories, comentários e métricas de múltiplas contas profissionais do Instagram usando a **API oficial da Meta** (`graph.facebook.com/v23.0` e `graph.instagram.com`), com cache local de mídia e sem dependência de plugins ou serviços de terceiros.

---

## Demonstração em Funcionamento

> *Nota: conta e imagens ilustrativas geradas localmente para demonstração do layout e da interface real do plugin.*

### Feed em Grade + Cabeçalho com Stories
![Feed em grade com cabeçalho e anel de stories](./docs/media/feed-grid.png)

### Lightbox Acessível (Carrossel, Legenda e Comentários)
![Lightbox acessível com legenda e comentários](./docs/media/feed-lightbox.png)

### Painel Administrativo no WordPress

#### Gerenciamento de Contas e Conexão com a Meta
![Gerenciamento de contas e token Meta no WordPress](./docs/media/admin-contas.png)

#### Gerador Visual de Shortcode com Pré-visualização
![Gerador visual de shortcode com pré-visualização](./docs/media/admin-gerador.png)

#### Painel de Métricas (Portal, Instagram Insights e Unificado)
![Painel de métricas Portal e Instagram Insights](./docs/media/admin-metricas.png)

---

## Principais Funcionalidades

- **Múltiplas contas e Multisite**: suporte a várias contas profissionais do Instagram no mesmo site (ou rede Multisite), com conta padrão configurável e seleção por feed (`conta`).
- **Cache local de mídia**: download e armazenamento local das imagens (JPG até 1080px, variante de 640px e WebP quando suportado pelo servidor) e stories ativos (24h), evitando links expirados da CDN do Instagram.
- **Exibição flexível**:
  - Shortcode `[wp_instagram_feed]` com personalização completa (layout `grid` ou `carrossel`, quantidade de posts, colunas, legenda, curtidas, comentários, cabeçalho, botão seguir, carregar mais, lightbox e stories).
  - **Bloco Gutenberg** nativo (`wpig/instagram-feed`) com pré-visualização server-side no editor.
  - Elemento nativo para **WPBakery Page Builder**.
  - **Templates sobrescrevíveis** pelo tema (`templates/feed.php`, `header.php`, `card.php`, `lightbox.php`, `stories.php`).
- **Stories (24h)**: anel indicador no avatar do cabeçalho e visualizador em tela cheia acessível (teclado, toque, pausa e barra de progresso).
- **Lightbox acessível**: navegação por teclado, galeria de carrosséis, exibição de legendas e comentários.
- **Moderação**: ocultação individual de publicações, comentários e respostas diretamente pelo painel.
- **Métricas em 3 abas**:
  - **Portal**: impressões e cliques anônimos no feed do site via `navigator.sendBeacon` (sem cookies nem rastreamento pessoal).
  - **Instagram**: dados agregados via Meta Insights API (alcance, visualizações, interações, seguidores, stories e audiência).
  - **Unificado**: comparação combinada Portal × Instagram com gráficos e exportação CSV (UTF-8 com BOM).
- **Segurança**:
  - Tokens criptografados em repouso com **AES-256-CBC + HMAC-SHA256** derivados de `AUTH_KEY` e `SECURE_AUTH_SALT` do `wp-config.php`.
  - Suporte a `appsecret_proof` (HMAC-SHA256) e definição de `WPIG_APP_ID` / `WPIG_APP_SECRET` via constantes no `wp-config.php`.
  - Controle granular de acesso por **capabilities** (`wpig_manage`, `wpig_builder`, `wpig_analytics`, `wpig_moderate`).
- **Sincronização resiliente**: suporte a Cron do servidor (`wp-cron.php` / `wp-cli`), modo automático pelas visitas e execução ao acessar o painel (`fastcgi_finish_request()`), com alertas no painel e por e-mail.

---

## Requisitos

- **WordPress** 6.0 ou superior
- **PHP** 7.4 ou superior (recomendado OpenSSL habilitado para criptografia de tokens)
- **Conta Profissional do Instagram** (Empresa ou Criador de conteúdo — contas pessoais não são suportadas pela API da Meta)
- **Portfólio Empresarial (Meta Business Suite)** com uma **Página do Facebook** vinculada à conta do Instagram

---

## Passo a Passo Completo de Implementação

Siga as etapas abaixo na ordem para configurar sua conta na Meta, instalar o plugin no WordPress e publicar seu primeiro feed.

### Parte 1 — Preparação da Conta na Meta (Obrigatório)

#### 1. Transformar o Instagram em Conta Profissional e vincular a uma Página do Facebook
1. No aplicativo do Instagram, acesse **Perfil → Configurações → Tipo de conta e ferramentas** e confirme que a conta é **Profissional** (**Empresa** ou **Criador de conteúdo**).
2. Acesse o [Meta Business Suite](https://business.facebook.com/latest/settings/pages) com um usuário administrador do portfólio empresarial.
3. Vá em **Configurações → Páginas → selecione a Página do Facebook → Ativos conectados → Conectar → Conta do Instagram** e faça login na conta do Instagram que deseja exibir no site.

#### 2. Criar o App na Meta for Developers
1. Acesse [Meta for Developers](https://developers.facebook.com/apps) e clique em **Criar aplicativo**.
2. Escolha o caso de uso/tipo **Empresa** (Business) e informe o nome do seu app (ex.: `MeuAppInstagram`).
3. Após criar o app, vá em **Configurações do aplicativo → Básico** e anote:
   - **ID do Aplicativo** (`WPIG_APP_ID`)
   - **Chave Secreta do Aplicativo** (`WPIG_APP_SECRET`)
4. Adicione os produtos necessários ao app (como **Login do Facebook para Empresas** / permissões da Graph API do Instagram, caso solicitado no painel do app) e vincule o app ao seu Portfólio Empresarial.

> **Importante:** Apps novos da Meta usam o modelo unificado de Graph API do Facebook e exigem **Token de Usuário do Sistema (SUAT)**, que não expira e é o método recomendado pelo plugin.

#### 3. Criar Usuário do Sistema e Gerar o Token Permanente (SUAT)
1. No [Meta Business Suite](https://business.facebook.com/latest/settings/system_users), abra **Configurações do negócio → Usuários → Usuários do sistema → Adicionar**.
2. Dê um nome ao usuário (ex.: `wp-instagram-feed-system`), selecione a função **Admin** e confirme.
3. Selecione o usuário criado e clique em **Atribuir ativos**:
   - Em **Aplicativos**: selecione o app criado no passo anterior e marque acesso total / gerenciar aplicativo.
   - Em **Páginas**: selecione a(s) Página(s) do Facebook vinculada(s) ao Instagram.
   - Em **Contas do Instagram**: selecione a(s) conta(s) profissional(is) do Instagram (marque acesso de conteúdo e comentários).
   - Salve as alterações.
4. Clique em **Gerar token**:
   - Escolha o **App** criado.
   - Em expiração do token, selecione **Nunca** (Never).
   - Marque exatamente as seguintes permissões:
     - `instagram_basic`
     - `instagram_manage_comments`
     - `instagram_manage_insights` *(necessária para a aba **Métricas → Instagram**; sem ela o feed funciona normalmente, mas sem Insights)*
     - `pages_show_list`
     - `pages_read_engagement`
     - `business_management` *(recomendada para descoberta automática das contas pelo plugin)*
5. Copie e guarde o token gerado em local seguro (ele não expira).

---

### Parte 2 — Instalação e Configuração no WordPress

#### 4. Instalar e ativar o plugin
1. Clone ou baixe este repositório e copie a pasta `wp-instagram-feed` para `wp-content/plugins/` do seu WordPress (ou compacte em `.zip` e envie via **Plugins → Adicionar Novo → Enviar Plugin**).
2. Ative o plugin **WP Instagram Feed** no painel do WordPress (em instalações Multisite, pode ser ativado por site ou na rede).

#### 5. Configurar as credenciais do App no `wp-config.php` *(opcional, recomendado)*
O App Secret **nunca** é salvo no banco de dados. Adicione as constantes abaixo no `wp-config.php` antes da linha `/* That's all, stop editing! */`:

```php
define( 'WPIG_APP_ID', '000000000000000' );
define( 'WPIG_APP_SECRET', 'sua-chave-secreta-do-app' );
```

- Com `WPIG_APP_SECRET` definido, todas as requisições enviam `appsecret_proof` (HMAC-SHA256).
- Com `WPIG_APP_ID` + `WPIG_APP_SECRET` definidos, o plugin consulta `/debug_token` ao salvar para exibir validade e permissões do token.

#### 6. Conectar a conta no painel do WordPress
1. No menu lateral do WordPress, acesse **Instagram → Contas**.
2. No cartão **Conexão com a Meta** (ou em **Adicionar conta**), cole o **Token de Usuário do Sistema** gerado no passo 3 e clique em **Salvar token e procurar contas** (ou informe manualmente o **ID da conta do Instagram** no formulário avançado).
3. Se o token der acesso a várias contas, selecione quais deseja adicionar e clique em **Adicionar selecionadas**.
4. A primeira sincronização ocorre automaticamente na conexão. A primeira conta adicionada torna-se a **conta padrão (★)**.

#### 7. Configurar a atualização automática (Sincronização)
Em **Instagram → Configurações → Atualização automática**, escolha o modo ideal para seu servidor:
- **Automático pelas visitas** *(padrão)*: não depende de crontab externo e atualiza em segundo plano no fim da requisição (`fastcgi_finish_request()`).
- **Cron do servidor**: recomendado para alto tráfego caso você tenha crontab no servidor (ex. com WP-CLI a cada 5 minutos):
  ```cron
  */5 * * * * /usr/local/bin/wp cron event run --due-now --url=https://seusite.com.br/ --path=/var/www/html/wordpress --quiet
  ```
- **Ao acessar o painel**: executa apenas quando usuários autorizados acessam o `wp-admin`.

#### 8. Exibir o feed no site
Você pode inserir o feed de três formas:
- **Shortcode**: cole `[wp_instagram_feed]` em qualquer página, post ou widget.
- **Bloco Gutenberg**: adicione o bloco **Feed do Instagram (WPIG)** e ajuste as opções na barra lateral.
- **WPBakery Page Builder**: adicione o elemento **Feed do Instagram (WPIG)**.

##### Parâmetros disponíveis no shortcode

| Parâmetro | Padrão | Valores / Descrição |
| --- | --- | --- |
| `conta` | `""` | `@usuario` ou ID da conta cadastrada (`""` = conta padrão) |
| `posts` | `9` | Quantidade de publicações (`1` a `50`) |
| `colunas` | `3` | Colunas no grid (`1` a `6`) |
| `layout` | `grid` | `grid` ou `carrossel` |
| `tempo` | `""` | Intervalo do carrossel em segundos (`0` = manual) |
| `cabecalho` | `sim` | `sim` ou `nao` (foto, nome e números do perfil) |
| `seguir` | `""` | `sim` ou `nao` (botão "Seguir" no cabeçalho) |
| `legenda` | `sim` | `sim` ou `nao` |
| `curtidas` | `sim` | `sim` ou `nao` |
| `comentarios` | `sim` | `sim` ou `nao` |
| `carregar_mais` | `sim` | `sim` ou `nao` |
| `ver_mais` | `nao` | `sim` ou `nao` |
| `lightbox` | `sim` | `sim` ou `nao` |
| `stories` | `sim` | `sim` ou `nao` |

```text
[wp_instagram_feed conta="suaconta" posts="6" colunas="3" layout="carrossel" tempo="4" cabecalho="sim" seguir="sim" stories="sim"]
```

##### Sobrescrever templates pelo tema *(opcional)*
Copie qualquer arquivo de `templates/` (`feed.php`, `header.php`, `card.php`, `lightbox.php`, `stories.php`) para `wp-content/themes/seu-tema/wp-instagram-feed/` para personalizar a marcação HTML sem editar o plugin.

---

## Estrutura do Plugin

```text
wp-instagram-feed/
├── wp-instagram-feed.php       # Bootstrap, constantes WPIG_*, hooks e migrações
├── uninstall.php               # Limpeza completa de options, tabela, cron, caps e arquivos
├── readme.txt                  # Documentação detalhada no padrão WordPress.org
├── LICENSE                     # Licença GPL-2.0-or-later e aviso de créditos
├── assets/                     # CSS e JS de feed, stories, admin e gerador
├── blocks/feed/                # Bloco Gutenberg (block.json + editor.js)
├── includes/                   # Classes de API, Sync, Crypto, Cron, Analytics, Cache, Shortcode, Bloco e WPBakery
│   └── admin/                  # Subpáginas administrativas (Contas, Gerador, Métricas, Moderação, Configurações, Permissões, Ajuda)
└── templates/                  # Templates HTML sobrescrevíveis pelo tema
```

---

## Licença e Créditos

Este projeto é de autoria de **Inácio Almeida** ([@InacioAlmeida7](https://github.com/InacioAlmeida7)) e está licenciado sob **GPL-2.0-or-later** — veja o arquivo [LICENSE](./LICENSE).

Ao utilizar, modificar ou redistribuir este plugin em seus projetos ou ambientes, **mantenha os créditos ao autor original** e os avisos de copyright presentes no código e na licença.
