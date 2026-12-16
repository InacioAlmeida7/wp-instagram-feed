# WP Instagram Feed

Plugin WordPress completo e autônomo para exibição de feeds, stories, comentários e métricas de múltiplas contas profissionais do Instagram usando a API oficial da Meta (Graph API / Instagram Login), com cache local de imagens e total independência de plugins de terceiros.

## Principais Funcionalidades

- **Múltiplas contas**: suporte a várias contas profissionais do Instagram no mesmo site (incluindo multisite), com conta padrão configurável e seleção por feed (`conta`).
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
  - Tokens criptografados em repouso com **AES-256-CBC + HMAC-SHA256** derivados dos salts do `wp-config.php`.
  - Suporte a `appsecret_proof` (HMAC-SHA256) e definição de `WPIG_APP_ID` / `WPIG_APP_SECRET` via constantes no `wp-config.php`.
  - Controle granular de acesso por **capabilities** (`wpig_manage`, `wpig_builder`, `wpig_analytics`, `wpig_moderate`).
- **Sincronização resiliente**: suporte a WP-Cron, cron de servidor (`wp-cli` / `wp-cron.php`) e modo automático pelas visitas / painel, com alertas por e-mail e no wp-admin em caso de falha ou expiração de token.

## Requisitos

- WordPress 6.0 ou superior
- PHP 7.4 ou superior (recomendado OpenSSL habilitado para criptografia de tokens)
- Conta Profissional do Instagram (Empresa ou Criador de conteúdo) vinculada a um App da Meta

## Instalação

1. Copie a pasta `wp-instagram-feed` para `wp-content/plugins/` (ou compacte em `.zip` e envie via **Plugins → Adicionar Novo → Enviar Plugin**).
2. Ative o plugin no painel do WordPress.
3. *(Opcional, recomendado)* Adicione as credenciais do app da Meta no `wp-config.php`:
   ```php
   define( 'WPIG_APP_ID', '000000000000000' );
   define( 'WPIG_APP_SECRET', 'sua-chave-secreta-do-app' );
   ```
4. Acesse **Instagram → Contas** no menu administrativo e conecte sua conta via **Token de Usuário do Sistema (Graph do Facebook)** ou **OAuth do Instagram**.
5. Insira o feed em qualquer página usando:
   - Shortcode: `[wp_instagram_feed]`
   - Bloco Gutenberg: **Feed do Instagram (WPIG)**
   - Elemento WPBakery: **Feed do Instagram (WPIG)**

## Exemplos de Shortcode

```text
[wp_instagram_feed]
[wp_instagram_feed conta="suaconta" posts="6" colunas="3" layout="carrossel" tempo="4" cabecalho="nao" seguir="sim"]
[wp_instagram_feed posts="9" colunas="3" stories="sim" lightbox="sim" carregar_mais="sim"]
```

## Estrutura do Plugin

```text
wp-instagram-feed/
├── wp-instagram-feed.php       # Bootstrap, hooks de ativação/desativação e migrações
├── uninstall.php               # Limpeza completa de options, tabela, cron, caps e arquivos
├── readme.txt                  # Documentação detalhada no padrão WordPress.org
├── assets/                     # CSS e JS de feed, stories, admin e gerador
├── blocks/feed/                # Bloco Gutenberg (block.json + editor.js)
├── includes/                   # Classes de API, Sync, Crypto, Cron, Analytics, Cache, Shortcode, Bloco e WPBakery
│   └── admin/                  # Subpáginas administrativas (Contas, Gerador, Métricas, Moderação, Configurações, Permissões, Ajuda)
└── templates/                  # Templates HTML sobrescrevíveis pelo tema
```

## Licença

GPL-2.0-or-later — veja [LICENSE](https://www.gnu.org/licenses/gpl-2.0.html).
