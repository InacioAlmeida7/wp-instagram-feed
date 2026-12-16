=== WP Instagram Feed ===
Contributors: inacioalmeida7
Tags: instagram, feed, galeria, redes sociais
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Plugin WordPress para exibição de feed do Instagram: cache local de imagens, lightbox acessível, comentários, shortcode, bloco Gutenberg e elemento WPBakery.

== Description ==

O plugin exibe as publicações de uma conta Profissional do Instagram usando a API oficial da Meta, em um de dois modos de conexão:

* **Graph do Facebook / token de usuário do sistema** (recomendado; obrigatório para apps novos da Meta, que usam a “API com login unificado”): chamadas a `graph.facebook.com/v23.0` com o ID da conta profissional do Instagram. O token não expira.
* **Instagram (API com login do Instagram)**: OAuth em instagram.com e chamadas a `graph.instagram.com`; token de 60 dias renovado automaticamente toda semana. Disponível apenas para apps antigos.

* Múltiplas contas do Instagram no mesmo site, com conta padrão e escolha da conta por feed (atributo `conta`).
* Sincronização periódica via WP-Cron (perfil, publicações e comentários) de todas as contas.
* Métricas em três abas: **Portal** (impressões e cliques anônimos no feed do site), **Instagram** (totais agregados da Meta/Insights: seguidores, alcance, visualizações, interações, publicações, stories e público) e **Unificado** (portal × Instagram no mesmo período), com comparação com o período anterior, gráficos e exportação CSV. Não registramos quem viu ou clicou.
* Stories ativos (24h) no cabeçalho do feed, com visualizador em tela cheia e mídia servida localmente.
* Permissões próprias (capabilities) por papel: Administradores gerenciam contas e configurações; Editores usam o gerador de shortcode, as métricas e a moderação.
* Imagens baixadas e servidas localmente (JPG até 1080px, variante de 640px e WebP quando o servidor suporta).
* Token de acesso armazenado criptografado (AES-256-CBC + HMAC); no modo Instagram, renovado automaticamente toda semana.
* Alertas no painel e por e-mail (no máximo um por tipo a cada 24 horas) quando a renovação falha, o token está perto de expirar ou a sincronização falha 3 vezes seguidas.
* Moderação: ocultar publicações específicas do feed e também comentários ou respostas individuais (em Moderação → “Comentários (N)”).
* Shortcode `[wp_instagram_feed]`, bloco “Feed do Instagram (WPIG)” e elemento WPBakery.
* Templates sobrescrevíveis pelo tema.
* Compatível com multisite (dados e configurações por site).

== Installation ==

1. Copie a pasta `wp-instagram-feed` para `wp-content/plugins/`.
2. Ative o plugin no site desejado (em multisite, a ativação pode ser por site ou na rede).
3. (Opcional, recomendado) Adicione as credenciais do app da Meta ao `wp-config.php` (veja abaixo).
4. Acesse **Instagram → Contas** no menu do painel e, em **Adicionar conta**, cole o token de usuário do sistema (veja “Conexão recomendada”). Em apps antigos, também é possível usar **Conectar com o Instagram**.
5. A primeira sincronização é feita logo após a conexão. Depois, o WP-Cron mantém o feed atualizado.
6. Insira `[wp_instagram_feed]` na página desejada.

= Constantes no wp-config.php =

O App Secret **nunca** é salvo no banco de dados; ele deve ser definido somente por constante. Adicione antes da linha `/* That's all, stop editing! */`:

`define( 'WPIG_APP_ID', '000000000000000' );`
`define( 'WPIG_APP_SECRET', 'chave-secreta-do-app-instagram' );`

`WPIG_APP_ID` é opcional: se não for definida, o App ID pode ser informado na aba **Configurações** do plugin. Quando definida, a constante tem prioridade.

O token é criptografado com uma chave derivada de `AUTH_KEY` e `SECURE_AUTH_SALT`. Se essas chaves forem alteradas, o token deixa de ser legível e será necessário reconectar a conta (o painel avisa).

No modo Graph do Facebook, quando `WPIG_APP_SECRET` está definido, toda chamada envia `appsecret_proof` (HMAC-SHA256 do token com o App Secret), e com `WPIG_APP_ID` + `WPIG_APP_SECRET` o plugin consulta `/debug_token` ao salvar para registrar a validade e as permissões do token. Sem as constantes, o token é salvo como “não expira”.

= Conexão recomendada: token de usuário do sistema (Graph do Facebook) =

Apps novos da Meta exibem “A configuração da API com login do Instagram não está disponível para apps mais recentes. Seu app usa a configuração da API com login unificado”, e o fluxo **Conectar com o Instagram** falha com “Invalid platform app”. Nesse caso use um token de usuário do sistema (SUAT), que não expira:

1. Acesse https://business.facebook.com → **Configurações do negócio** → **Usuários** → **Usuários do sistema** → **Adicionar** (função **Admin**).
2. Selecione o usuário criado → **Atribuir ativos**: atribua o app (**MeuAppInstagram**) e a conta do Instagram do site (e a Página do Facebook vinculada, se houver).
3. Clique em **Gerar token**, escolha o app, expiração **Nunca** e as permissões `instagram_basic`, `instagram_manage_comments`, `instagram_manage_insights`, `pages_show_list` e `pages_read_engagement`. A permissão `instagram_manage_insights` é necessária para a aba **Métricas → Instagram** (sem ela, o feed funciona normalmente e a aba mostra “Métricas do Instagram indisponíveis”). Adicione `business_management` se quiser que o plugin descubra as contas automaticamente pelas Páginas.
4. No WordPress, **Instagram → Contas → Adicionar conta**: mantenha o tipo **Token de usuário do sistema / Graph do Facebook**, cole o token e, opcionalmente, o **ID da conta do Instagram**.
5. **Conectar contas novas sem colar o token de novo:** o primeiro token Graph do Facebook válido fica salvo (criptografado, option `wpig_system_token`, sem autoload) como **token do sistema**. O cartão **Conexão com a Meta** mostra a situação do token (válido/inválido, validade, permissões via `/debug_token` quando `WPIG_APP_ID`/`WPIG_APP_SECRET` existem, data da última verificação) e os botões **Procurar contas novas**, **Verificar agora** e **Trocar token** (as contas já conectadas que o novo token alcança passam a usá-lo). Para não precisar trocar o token a cada conta nova, atribua ao usuário do sistema **todas** as Páginas e contas do Instagram do portfólio.
6. Para uma conta nova (ex.: conta oficial), quem tem a permissão `wpig_manage` segue o assistente **Como conectar uma nova conta**: conta Profissional → ligar à Página (Business Suite → Configurações → Páginas → [Página] → Ativos conectados → Conectar → Conta do Instagram) → Usuários do sistema → wp-instagram-feed-system → Atribuir ativos (Página + conta) → **Procurar contas novas** → marcar → **Adicionar selecionadas** (sincroniza na hora; a primeira conta vira a padrão). Erros comuns aparecem em linguagem simples: token inválido (190), token sem acesso à conta (10/200/100) e conta não ligada a uma Página.
7. No formulário avançado, se o ID não for informado, o plugin consulta `/me/accounts`; se o token der acesso a várias contas do Instagram, a tela lista todas para você escolher quais adicionar (o mesmo token pode ser usado por várias contas). Se não encontrar nenhuma, informe o ID numérico manualmente: Meta Business Suite → Configurações → Contas do Instagram, ou Graph API Explorer (`me/accounts?fields=instagram_business_account`).

Esse token não expira e **não** é renovado: o painel mostra “Não expira”, e a renovação semanal e os alertas de expiração aplicam-se somente ao modo Instagram. Se o token for revogado (erro 190), gere um novo e salve-o novamente.

= Criação do app na Meta (modo Instagram — somente apps antigos) =

1. Acesse https://developers.facebook.com/apps e crie um app do tipo **Empresa**.
2. Adicione o produto **Instagram** e escolha **API com login do Instagram**.
3. Em **Configurar login comercial do Instagram**, cadastre exatamente a URI de redirecionamento:
   `https://seusite.com.br/wp-admin/admin.php?page=wp-instagram-feed`
   (em outro ambiente, use o endereço exibido na página **Instagram → Contas**).
4. Copie o **ID do app do Instagram** e a **Chave secreta do app do Instagram** para as constantes acima (não confundir com o ID do app do Facebook).
5. Permissões (scopes) solicitadas: `instagram_business_basic` e `instagram_business_manage_comments` (filtro `wpig_oauth_scopes` para alterar).
6. Enquanto o app estiver em modo de desenvolvimento, adicione a conta do Instagram como **testadora** em Funções do app e aceite o convite no Instagram (Configurações > Apps e sites).

**Conta Profissional obrigatória:** a conta do Instagram precisa ser do tipo Empresa ou Criador de conteúdo. Contas pessoais não funcionam com esta API.

= Token manual do Instagram (alternativa) =

Em **Instagram → Contas → Adicionar conta**, escolhendo o tipo **Token do Instagram (graph.instagram.com)**, é possível colar um token de longa duração gerado no painel da Meta (Instagram > Gerar tokens de acesso). O plugin valida o token e o armazena criptografado.

= Modo de execução: Automático pelas visitas (padrão) =

O ambiente usa `define( 'DISABLE_WP_CRON', true );`, não há crontab e o `wp-cron.php` chamado de fora responde 401 (login do site). Por isso o padrão (setting `cron_mode` = `visits`) é **Automático pelas visitas (recomendado neste servidor)**:

* Ao renderizar um feed, o plugin verifica (sem HTTP, só lendo opções) se há evento do plugin vencido e, nesse caso, envia `tick: true` no config do feed. O mesmo vale para as páginas do plugin no wp-admin.
* O navegador faz então **uma única** chamada por carregamento, via `navigator.sendBeacon` (ou `fetch` com `keepalive`), para `admin-ajax.php?action=wpig_tick` — endpoint público (priv e nopriv), sem nonce e sem parâmetros. Nunca bloqueia a página.
* O endpoint responde na hora (`{"ran":0|1}`); se o modo for outro, se existir o lock `wpig_tick_lock` (5 min) ou se nada estiver vencido, não faz nada. Senão grava o lock, envia a resposta, chama `fastcgi_finish_request()` (se existir), `ignore_user_abort(true)` e `set_time_limit(300)` e executa os eventos vencidos.
* Com páginas servidas por cache, o `tick` pode estar desatualizado; o endpoint sempre confere de novo no servidor.
* Como as visitas são esporádicas, neste modo uma tarefa só é marcada como “Atrasado” quando a próxima execução passou há mais de 30 minutos.

Na atualização para 1.4.4, instalações com `cron_mode` = `server` que nunca tiveram execução pelo cron do servidor (wp-cron/WP-CLI, registrada como `server` em `wpig_cron_runs`) passam uma única vez para `visits` (flag `wpig_visits_migrated`).

= Cron do servidor (opcional) =

Modo **Cron do servidor**: o servidor executa os eventos pelo WP-CLI. Agende a cada 5 minutos no crontab do usuário do PHP (ex.: `www-data`):

`*/5 * * * * /usr/local/bin/wp cron event run --due-now --url=https://seusite.com.br/ --path=/var/www/html/wordpress --quiet`

O comando pronto (URL gerada com `home_url('/')` e caminho com `ABSPATH`) aparece com botão “Copiar” em Instagram → Configurações → Atualização automática. Em multisite é preciso uma linha por site que usa o plugin (trocando `--url`) ou uma linha para a rede inteira:

`*/5 * * * * /usr/local/bin/wp site list --field=url --path=/var/www/html/wordpress | xargs -I{} /usr/local/bin/wp cron event run --due-now --url={} --path=/var/www/html/wordpress --quiet`

Alternativa: em **Modo de execução**, “Ao acessar o painel”. Quando um usuário com qualquer permissão do plugin carrega uma página do wp-admin e há evento do plugin vencido, os eventos vencidos rodam no `shutdown`, depois de `fastcgi_finish_request()` (a página não fica mais lenta), no máximo 1 vez a cada 5 minutos (transient `wpig_admin_cron_lock`). Sem acessos ao painel, nada é atualizado.

Frequências (Configurações → Atualização automática):

* **Publicações** — `wpig_cron_sync`: a cada 15 min (`wpig_15min`), 30 min (`wpig_30min`), 1 h (`hourly`, padrão), 2x ao dia ou 1x ao dia (setting `sync_interval`).
* **Stories** — `wpig_cron_stories`: a cada 15 min (padrão), 30 min, 1 h ou desligado (setting `stories_interval`; desligado desagenda o evento e não busca stories novos; os já baixados expiram normalmente).
* **Renovação de token** — `wpig_cron_refresh`: semanal (somente modo Instagram, token válido por 60 dias; no modo Graph do Facebook não faz nada).
* **Métricas do Instagram** — sem evento próprio: rodam uma vez por dia dentro de `wpig_cron_sync` (última execução registrada como `insights` em `wpig_cron_runs`).
* `wpig_cron_sync_continue` — evento avulso para concluir o processamento de imagens quando uma sincronização excede o tempo limite.

O bloco **Situação dos agendamentos** (Configurações e, resumido, Moderação) mostra frequência, última execução (option `wpig_cron_runs`), próxima execução e situação (“Atrasado” quando a próxima execução passou há mais de 10 minutos — 30 no modo pelas visitas; o aviso explica o modo atual e, fora do modo “Cron do servidor”, o comando fica recolhido em “Para a equipe de infraestrutura (opcional)”). O botão **Executar tarefas agendadas agora** (`wpig_moderate` ou `wpig_manage`) sincroniza todas as contas e os stories na hora.

Ao exibir o feed nenhuma chamada HTTP é feita; se o token vencer em menos de 7 dias, apenas é agendada uma renovação imediata. No modo “Cron do servidor”, se a sincronização não rodar por mais de 3 horas com `DISABLE_WP_CRON` ativo, o painel exibe um aviso.

Se o token expirar, o feed continua exibindo o último cache local (sem novas publicações) até uma nova conexão. **Remover** uma conta em Instagram → Contas apaga o token dela e também o cache e as imagens da conta, removendo-a dos feeds.

== Múltiplas contas ==

* Cada conta é identificada pelo ID numérico da conta profissional do Instagram e guardada na option `wpig_accounts` (token sempre criptografado). A **conta padrão** (setting `default_account`) é usada por feeds sem o atributo `conta` e pela página Métricas ao abrir.
* Caches por conta: `wpig_profile_{id}`, `wpig_media_{id}`, `wpig_comments_{id}`, `wpig_sync_status_{id}`, Insights da Meta `wpig_insights_{id}` e histórico diário `wpig_history_{id}` (veja “Métricas”), comentários ocultos `wpig_hidden_comments_{id}` (todas apagadas ao remover a conta ou desinstalar); publicações ocultas em `wpig_hidden` (`id da conta => [IDs]`). Imagens em `uploads/[sites/N/]wp-instagram-feed/{id}/`.
* O cron sincroniza todas as contas conectadas (as sincronizadas há mais tempo primeiro) dentro do orçamento de tempo; contas não concluídas ficam em `wpig_sync_queue` e são processadas pelo evento `wpig_cron_sync_continue`. Uma sincronização por vez (lock `wpig_sync_lock`).
* Feed de uma conta específica: `[wp_instagram_feed conta="suaconta"]` (aceita @usuário ou ID).
* API para desenvolvedores: `WPIG_Accounts` (cadastro/tokens), `WPIG_Repository` (leitura do cache; todos os métodos aceitam a conta por ID ou usuário, `''` = padrão), `WPIG_Sync::run( $forcar_comentarios, $conta )`, `WPIG_Analytics::site_stats( $conta, $dias )`, `instagram_stats( $conta, $dias )` e `unified_stats( $conta, $dias )`.

= Atualização a partir da 1.2 =

Basta substituir os arquivos: no primeiro carregamento de cada site, o plugin migra o token (`wpig_token`) e os caches para a nova estrutura (conta = ID do Instagram), move as imagens para a subpasta da conta, converte as publicações ocultas, define a conta padrão, concede as permissões padrão e cria a tabela de estatísticas. A migração é idempotente (controlada pela option `wpig_db_version`). Se alguma imagem não puder ser movida, as URLs continuam apontando para a pasta antiga e uma sincronização é agendada imediatamente para concluir a troca — o feed não fica vazio.

== Permissões ==

O plugin usa capabilities próprias, atribuídas por papel em **Instagram → Permissões** (somente quem tem `wpig_manage`):

* `wpig_manage` — contas e tokens, configurações técnicas, limpar cache, permissões, ajuda técnica. Padrão: `administrator`.
* `wpig_builder` — gerador de shortcode com pré-visualização. Padrão: `administrator`, `editor`.
* `wpig_analytics` — página Métricas. Padrão: `administrator`, `editor`.
* `wpig_moderate` — ocultar publicações e “Sincronizar agora”. Padrão: `administrator`, `editor`.

As permissões padrão são concedidas na ativação e na atualização (somente a papéis que existem no site; filtro `wpig_default_roles_map`). O mapa fica na option `wpig_roles_map`. O papel `administrator` mantém sempre todas as capabilities e o super administrador da rede tem acesso a tudo. Na desinstalação as capabilities são removidas de todos os papéis.

== Métricas ==

Página **Instagram → Métricas** (capability `wpig_analytics`), com seletor de conta e período (7, 30 ou 90 dias) e três sub-abas (parâmetro `aba=portal|instagram|unificado`; conta e período são mantidos ao trocar de aba). Cada aba tem seu **Exportar CSV**. A nota de privacidade (LGPD) aparece em todas.

= Aba Portal =

Contagem anônima e própria do plugin, feita só neste site — “Contamos apenas impressões e cliques feitos neste site, de forma anônima. Não registramos quem viu ou clicou.”

* **Impressões** (`impression`): o feed apareceu na tela do visitante ao rolar a página (contada uma vez por carregamento do feed).
* Cliques: **Stories abertos** (`story`), **Publicações ampliadas** (`open`), **Cliques em Seguir** (`follow`), **Cliques em Ver no Instagram** (`instagram`) e **Carregar mais** (`more`).
* **Cliques ÷ impressões** (taxa de cliques do feed).
* Comparação (▲▼ em %) com os mesmos dias imediatamente anteriores, gráfico diário (impressões e cliques, por tipo) e **Publicações mais ampliadas** (as 10 com mais cliques para ampliar).
* CSV: “Impressões e cliques por dia” ou “Publicações mais ampliadas”.

= Aba Instagram (requer `instagram_manage_insights`) =

Totais agregados da Meta (Graph v23, Insights) do período. O token precisa da permissão `instagram_manage_insights` (no modo Instagram, `instagram_business_manage_insights`, adicionável pelo filtro `wpig_oauth_scopes`); sem ela a aba mostra “Métricas do Instagram indisponíveis” e o resto do plugin segue funcionando.

* KPIs: **Seguidores** (e variação no período), **Alcance** (soma diária), **Visualizações**, **Contas com engajamento**, **Interações**, **Taxa de engajamento** (interações ÷ alcance), **Cliques no link do perfil** e **Novos seguidores / deixaram de seguir** (só contas com 100+ seguidores), com comparação ao período anterior.
* Gráficos SVG (sem bibliotecas externas): evolução diária (alcance e visualizações, seguidores, interações, cliques no perfil) e barras de interações por tipo (curtidas, comentários, salvamentos, compartilhamentos; atual × anterior).
* **Publicações**: tabela ordenável com miniatura local, data, tipo, alcance, visualizações, curtidas, comentários, salvos, compartilhamentos, interações e taxa de engajamento, com o top 5 em destaque.
* **Stories**: alcance, visualizações, respostas, compartilhamentos e navegação dos stories dos últimos 30 dias (a Meta só fornece essas métricas durante as 24h do story, por isso o plugin guarda uma cópia em `wpig_story_insights_{id}`; valores menores que 5 não são informados — erro #10, ignorado).
* **Público**: idade, gênero, cidades e países dos seguidores e de quem interagiu (mês atual) e melhor horário (`online_followers`), somente para contas com 100+ seguidores; abaixo disso a aba explica que a Meta não fornece esses dados.
* “Dados da Meta até {data}”: a Meta pode levar até 48h para consolidar os números, por isso o período da aba termina no último dia com dados e os 3 últimos dias são consultados de novo a cada coleta.
* Botão **Atualizar dados do Instagram** (nonce + `wpig_analytics`; `admin-post.php?action=wpig_insights_refresh`): força a coleta, respeitando a pausa por limite de uso.
* CSV: “Totais por dia”, “Publicações” ou “Stories”.

Coleta (classe `WPIG_Analytics`), feita **uma vez por dia dentro da sincronização das publicações** (tarefa “Métricas do Instagram” na Situação dos agendamentos), dentro do orçamento de tempo do sync; se não couber, continua na sincronização seguinte (no máximo 1x por hora):

* `reach` com `period=day` (série diária, janelas de até 30 dias);
* `views`, `accounts_engaged`, `total_interactions`, `likes`, `comments`, `shares`, `saves` e `profile_links_taps` com `metric_type=total_value`, um dia por chamada (até 30 dias por execução, preenchendo aos poucos os últimos 90);
* `follows_and_unfollows` (breakdown `follow_type`), `follower_demographics` / `engaged_audience_demographics` (`timeframe=this_month`; idade, gênero, cidade, país; semanal) e `online_followers` — somente com 100+ seguidores;
* métricas de cada publicação em cache (`reach`, `views`, `saved`, `shares`, `total_interactions`, `likes`, `comments`): diárias nos primeiros 7 dias, semanais depois;
* stories ativos: `reach`, `views`, `replies`, `shares` e `navigation`, junto com a sincronização dos stories (no máximo a cada 30 min por story).

Os dias usam o fuso da Meta (horário do Pacífico). Tudo é acumulado no histórico próprio `wpig_history_{id}` (merge por data, até 400 dias), que também guarda o número de seguidores a cada sincronização; o estado da coleta (situação, mensagens, métricas por publicação, público) fica em `wpig_insights_{id}`. Erros: #4/#17/#32/#613 (limite de uso) pausam a coleta da conta de forma progressiva (1h → 3h → 6h → 24h, transient `wpig_insights_backoff_{id}`; stories: 1h em `wpig_stories_backoff_{id}`); #10/#200 (sem permissão ou indisponível) marcam a aba como indisponível, com mensagem, e a coleta é tentada de novo no dia seguinte. Filtros: `wpig_collect_insights` (false desliga a coleta), `wpig_insights_time_budget`, `wpig_insights_max_day_calls`, `wpig_insights_backfill_days`.

= Aba Unificado =

Visão combinada do período (dias do site, terminando hoje). Explica que Portal = contagem anônima e própria do site e Instagram = dados agregados da Meta (todas as origens); as fontes não são somadas.

* **Exposição**: impressões no portal × visualizações no Instagram e participação do portal (impressões ÷ (impressões + visualizações)).
* **Engajamento**: cliques no portal × interações no Instagram e participação do portal.
* **Publicações vistas**: publicações ampliadas no portal ÷ visualizações no Instagram.
* **Seguidores**: cliques em Seguir pelo portal × novos seguidores (Meta, 100+ seguidores) ou ganho líquido de seguidores.
* Gráfico com as séries portal × Instagram por dia e tabela **Por publicação** (visualizações, alcance e interações da Meta + ampliações e “Ver no Instagram” no portal, e ampliações ÷ visualizações).
* CSV: “Portal × Instagram por dia” ou “por publicação”.

Todos os CSV (`admin-post.php?action=wpig_metrics_export`, capability `wpig_analytics` + nonce, parâmetro `tipo` = `diario`, `publicacoes`, `ig_diario`, `ig_publicacoes`, `ig_stories`, `uni_diario` ou `uni_publicacoes`) são UTF-8 com BOM e separador `;` (abrem direto no Excel), com proteção contra injeção de fórmulas e sem dados pessoais.

= Estatísticas do feed no site =

Tabela `{prefixo}wpig_stats` (por site): `day`, `account_id`, `media_id` (vazio = evento do feed), `event`, `hits`, com chave primária (day, account_id, media_id, event) e contagem agregada (`INSERT … ON DUPLICATE KEY UPDATE hits = hits + 1`). Eventos aceitos: `impression` (o feed apareceu na tela ao rolar; sempre do feed, sem publicação), `story` (visualizador de stories aberto; o ID do story só é guardado se for um story ativo da conta), `open` (publicação ampliada no lightbox), `follow` (“Seguir”), `instagram` (“Ver no Instagram”) e `more` (“Carregar mais”). O evento `view` das versões antigas continua rejeitado (o endpoint responde 400); registros antigos permanecem na tabela, mas não são exibidos.

O feed envia os eventos com `navigator.sendBeacon` para `admin-ajax.php?action=wpig_track&event=…&account=ID` (visitantes e usuários logados, sem nonce e sem cookies). O endpoint aceita apenas eventos da lista, contas cadastradas e publicações existentes no cache da conta. Anti-abuso: no máximo 300 eventos por dia por cliente (filtro `wpig_track_daily_limit`), contados em um transient cuja chave é um hash (HMAC) de IP + navegador + dia, que expira no fim do dia; IP e navegador nunca são gravados. Se o site estiver atrás de um proxy que mascare o IP dos usuários, aumente o limite pelo filtro. A coleta pode ser desligada em Configurações (`site_stats`); desligada, o endpoint ignora os eventos e o feed não os envia.

= API para desenvolvedores =

`WPIG_Analytics::site_stats( $conta, $dias )` devolve `totals`, `prev` e `delta` (% em relação ao período anterior) por evento, `clicks`, `ctr` (cliques ÷ impressões), `series` (diária) e `top_posts`. `instagram_stats( $conta, $dias )` devolve totais/comparação do Graph, `series`, `posts`, `stories`, `audience`, `data_until` e a situação da coleta; `unified_stats( $conta, $dias )` combina os dois. Também: `WPIG_Analytics::collect( $id )` (coleta agora) e `export_rows( $id, $dias, $tipo )`.

== Stories ==

* Os stories **ativos** (últimas 24h) de cada conta são sincronizados a cada 15 minutos por padrão (evento `wpig_cron_stories`; 15 min, 30 min, 1 h ou desligado em Configurações → Atualização automática) via `GET /{ig-user-id}/stories`; a mídia é baixada para `uploads/wp-instagram-feed/{id}/stories/` (imagem em JPG até 1080px; vídeo .mp4 até 50 MB, senão só a miniatura; vídeos com música licenciada vêm sem `media_url` e usam a miniatura) e apagada quando o story expira. Cache em `wpig_stories_{id}`.
* Destaques, stickers e stories expirados não são oferecidos pela API.
* No feed (atributo `stories="sim|nao"`, padrão `sim`; também no bloco, no WPBakery e no gerador): quando há stories ativos, o avatar do cabeçalho ganha o anel colorido e abre um visualizador em tela cheia acessível (teclado, toque, pausa, barras de progresso, “Ver no Instagram”). Sem stories, o cabeçalho fica como antes.
* Visitantes: o feed não informa à Meta quem viu o story; no site é contado apenas o evento anônimo `story`.

== Usage ==

= Shortcode =

`[wp_instagram_feed]`

`[wp_instagram_feed posts="6" colunas="3" layout="carrossel" cabecalho="nao" carregar_mais="nao"]`

Atributos (booleanos aceitam sim/não, yes/no, 1/0, true/false):

* `posts` (padrão `9`) — publicações exibidas inicialmente (máx. 50).
* `colunas` (padrão `3`) — colunas da grade (1 a 6). Reduzidas automaticamente em telas menores.
* `layout` (padrão `grid`) — `grid` ou `carrossel`.
* `cabecalho` (padrão `sim`) — avatar, nome, seguidores e botão “Seguir no Instagram”.
* `legenda` (padrão `sim`) — legenda truncada no card.
* `ver_mais` (padrão `nao`) — link “Ver mais no Instagram” no rodapé do feed. (O botão “ver mais” que expande a legenda truncada aparece sempre que a legenda é cortada.)
* `curtidas` (padrão `sim`) — número de curtidas.
* `comentarios` (padrão `sim`) — número de comentários e lista no lightbox.
* `lightbox` (padrão `sim`) — abre a publicação em janela sobreposta.
* `carregar_mais` (padrão `sim`) — botão “Carregar mais” (lê apenas o cache local).

= Endpoints AJAX públicos e cache de página =

“Carregar mais” (`wpig_load_more`) e a lista de comentários do lightbox (`wpig_comments`) usam `admin-ajax.php` também para visitantes **sem nonce**, por decisão de projeto: são somente leitura do mesmo cache local já exibido na página, nunca chamam a API do Instagram e um nonce embutido em páginas servidas por cache (Autoptimize, cache de página/proxy) expiraria após 12–24h, quebrando o botão. Os parâmetros são sanitizados e limitados (`limit` entre 1 e 50, `offset` ≥ 0, atributos normalizados como no shortcode, `media_id` alfanumérico e somente de publicações visíveis). O endpoint de estatísticas `wpig_track` também é público e sem nonce (veja “Métricas”), assim como `wpig_tick` (sem entrada; só executa eventos já vencidos do próprio plugin, no máximo 1x a cada 5 min). Todas as ações que gravam dados (contas, configurações, sincronização, moderação, permissões) exigem a capability correspondente do plugin e nonce.

O endereço do `admin-ajax.php` também é gravado no atributo `data-wpig-config` de cada feed, de modo que o JavaScript funciona mesmo se o Autoptimize agregar/adiar os scripts. Se a regra de firewall (Wordfence) bloquear `admin-ajax.php` para visitantes, apenas o “Carregar mais” deixa de funcionar; os comentários já vêm embutidos no HTML de cada card (filtro `wpig_embed_comments`).

= Bloco e WPBakery =

* Editor de blocos: bloco **Feed do Instagram (WPIG)**, com as mesmas opções no painel lateral.
* WPBakery: elemento **Feed do Instagram (WPIG)** (shortcode `wp_instagram_feed`).
* Elementor: use o widget **Shortcode** com `[wp_instagram_feed]`.

= Templates sobrescrevíveis =

Copie qualquer arquivo de `wp-content/plugins/wp-instagram-feed/templates/` (`feed.php`, `header.php`, `card.php`, `lightbox.php`) para `wp-content/themes/{seu-tema}/wp-instagram-feed/` e edite a cópia. Filtros disponíveis: `wpig_shortcode_atts`, `wpig_card_html`, `wpig_template_path`.

Filtros do backend: `wpig_api_version` (versão do Graph do modo Instagram, ex.: `v23.0`; padrão sem versão — o modo Graph do Facebook usa `v23.0`), `wpig_sync_time_budget` (segundos por sincronização; padrão 240 no cron e 25 no painel), `wpig_enable_webp`.

= Configurações =

* Publicações sincronizadas (padrão 24, máx. 50).
* Atualização automática: publicações (15 min, 30 min, 1 h — padrão —, 2x ou 1x ao dia), stories (15 min — padrão —, 30 min, 1 h ou desligado) e modo de execução (automático pelas visitas — padrão —, cron do servidor ou ao acessar o painel). Veja “Modo de execução”.
* Comentários por publicação (padrão 20; 0 desativa). Atualizados no máximo a cada 45 minutos, somente para publicações com comentários.
* Tamanho da legenda no card (padrão 120 caracteres).
* E-mail para alertas (padrão: e-mail do administrador do site).

== Privacy (LGPD) ==

* As imagens das publicações e o avatar são baixados e servidos a partir de `wp-content/uploads/[sites/N/]wp-instagram-feed/`. O navegador do visitante não faz requisições ao Instagram/Meta para exibir o feed, evitando o compartilhamento de IP e cookies com terceiros.
* Links “Ver no Instagram”, “Seguir” e vídeos levam ao site do Instagram somente quando o visitante clica.
* Comentários exibidos são conteúdo público da própria conta, armazenados em cache no banco do site e removidos quando a publicação sai do cache, quando a conta é removida ou na desinstalação.
* Estatísticas do feed no site (opcionais, ligadas por padrão): somente contadores agregados por dia, conta, publicação e tipo de evento. Não há cookies, identificadores, IP, navegador nem usuário gravados; o único dado derivado do visitante é um hash HMAC (IP + navegador + dia) usado como chave de um transient anti-abuso que expira no mesmo dia. Por serem anônimos e agregados, esses contadores não constituem dados pessoais (LGPD, art. 12).
* Insights da Meta (aba Métricas → Instagram): o plugin recebe e guarda somente números agregados (totais por dia, por publicação, por story e por faixa de público). Não é possível saber quem visualizou ou clicou em uma publicação ou story — nem pelo portal, nem pela Meta; nada que identifique pessoas é armazenado. A exportação CSV contém apenas números agregados.
* Stories: a mídia dos stories ativos é servida localmente (como as publicações) e apagada quando o story expira.

== Uninstall ==

Ao **excluir** o plugin pelo painel (não apenas desativar), em todos os sites da rede:

* são apagadas todas as options e transients `wpig_*` (contas e tokens, token do sistema `wpig_system_token`, configurações, caches por conta, ocultos, Insights `wpig_insights_*`, histórico diário `wpig_history_*`, stories `wpig_stories_*`, métricas de stories `wpig_story_insights_*`, pausas por limite da API `wpig_insights_backoff_*` / `wpig_stories_backoff_*`, `wpig_story_bad_metrics_*`, mapa de permissões, versão);
* é removida a tabela `{prefixo}wpig_stats`;
* as capabilities `wpig_*` são removidas de todos os papéis;
* são apagadas também `wpig_cron_runs` e `wpig_visits_migrated` e os transients `wpig_admin_cron_lock` e `wpig_tick_lock`;
* são removidos os agendamentos do WP-Cron (`wpig_cron_sync`, `wpig_cron_sync_continue`, `wpig_cron_refresh`, `wpig_cron_stories`);
* é apagada a pasta `uploads/wp-instagram-feed/` com as imagens locais de todas as contas (inclusive as subpastas `stories/`).

A desativação apenas remove os agendamentos e mantém os dados.

== Changelog ==

= 1.6.0 =
* Métricas em três sub-abas: **Portal** (impressões e cliques no feed do site), **Instagram** (totais da Meta) e **Unificado** (portal × Instagram), mantendo conta e período ao trocar de aba; CSV por aba e nota LGPD em todas.
* Novo evento anônimo `impression`: conta quando o feed aparece na tela ao rolar a página. Novos KPIs “Impressões” e “Cliques ÷ impressões”; o gráfico diário do portal mostra impressões e cliques.
* De volta a coleta de Insights da Meta (requer `instagram_manage_insights`), uma vez por dia dentro da sincronização: alcance diário, visualizações, contas com engajamento, interações por tipo, cliques no link do perfil, métricas por publicação, stories, novos seguidores e público (100+ seguidores), histórico diário próprio com seguidores (até 400 dias), “Dados da Meta até {data}”, pausa progressiva em #4/#17/#32/#613 e aviso de indisponível em #10/#200. Botão “Atualizar dados do Instagram” e tarefa “Métricas do Instagram” na Situação dos agendamentos.
* Unificado: participação do portal na exposição (impressões × visualizações), no engajamento (cliques × interações), publicações ampliadas ÷ visualizações, cliques em Seguir × novos seguidores, gráfico diário portal × Instagram e tabela por publicação.
* Novo: avanço automático do carrossel com o atributo `tempo` (segundos, 0–60; padrão 5 no carrossel; 0 = desligado). Pausa ao passar o mouse, focar, arrastar, com o lightbox aberto ou o feed fora da tela; respeita "menos movimento". Campo "Tempo do carrossel" no Gerador, bloco e WPBakery. Quem já usa layout="carrossel" passa a ter avanço automático; use tempo="0" para manter parado.
* Novo: arrastar para passar as publicações do carrossel (mouse; no toque, rolagem nativa), com encaixe no card; o arrasto não abre o lightbox.
* Novo: atributo `seguir` (botão "Seguir no Instagram") separado de `cabecalho` (foto, nome, @ e números). Sem `seguir`, o botão acompanha `cabecalho`.
* Melhoria: setas (carrossel, álbum, lightbox e stories) com ícone SVG centralizado; no lightbox ficam junto da janela da publicação.

= 1.5.0 =
* Contas: cartão “Conexão com a Meta” com o token do sistema salvo uma vez (criptografado, `wpig_system_token`), status, permissões, data de verificação, “Verificar agora” e “Trocar token” (atualiza as contas já conectadas).
* Botão “Procurar contas novas” usa o token salvo: lista as contas encontradas com avatar, @, nome e situação (já adicionada/nova) e “Adicionar selecionadas” (sincroniza na hora; a primeira vira padrão).
* Assistente “Como conectar uma nova conta”, em linguagem simples e com links diretos para o Business Suite.
* Mensagens amigáveis para token inválido (190), token sem acesso à conta (10/200/100) e conta não ligada a Página.
* Ajuda técnica e readme atualizados; a desinstalação remove a nova option.

= 1.4.4 =

* Novo modo de execução “Automático pelas visitas (recomendado neste servidor)”, agora o padrão: com evento vencido, a página do feed (ou do painel do plugin) faz uma chamada em segundo plano a `admin-ajax.php?action=wpig_tick` e as tarefas rodam depois da resposta (lock de 5 min). Instalações em “Cron do servidor” que nunca rodaram pelo cron migram uma vez para o novo modo.
* Situação dos agendamentos: no modo pelas visitas, “Atrasado” só após 30 minutos; o aviso explica o modo atual e o comando do crontab fica em “Para a equipe de infraestrutura (opcional)”. O aviso de 3 horas sem sincronizar aparece só no modo “Cron do servidor”.
* Moderação: a busca de comentários procura somente no texto do comentário/resposta (não mais pelo @autor).

= 1.4.3 =
* Moderação: a lista “Comentários (N)” de cada publicação foi substituída pela seção “Ocultar comentários”, com busca pelo texto (ou @autor) em todos os comentários e respostas em cache da conta — sem diferenciar maiúsculas nem acentos, até 50 resultados com o trecho destacado — e botão “Ocultar”/“Mostrar” que grava na hora (AJAX `wpig_comment_search` / `wpig_comment_toggle`, nonce + `wpig_moderate`).
* Nova lista “Comentários ocultos (N)”, paginada a cada 20, com “Mostrar” em cada item. “Salvar alterações” agora trata só das publicações.

= 1.4.2 =
* Lightbox: linha cinza discreta separando os comentários (e as respostas).
* Moderação: “Comentários (N)” em cada publicação permite ocultar comentários/respostas no site. O filtro é feito no servidor (HTML, JSON embutido e AJAX), persiste após novas sincronizações e fica em `wpig_hidden_comments_{id}` (apagada ao remover a conta ou desinstalar). O total oficial de comentários do Instagram não muda.

= 1.4.1 =
* Métricas passam a mostrar somente os cliques feitos no feed do site: Stories abertos, Publicações ampliadas, Cliques em Seguir, Cliques em Ver no Instagram e Carregar mais, com comparação ao período anterior, gráfico por dia, “Publicações mais ampliadas” e CSV só desses dados. Aviso: “Contamos apenas cliques feitos neste site. Não registramos quem clicou.”
* O evento `view` (exibição do feed) deixa de ser enviado pelo feed e é rejeitado pelo endpoint `wpig_track`; dados antigos ficam no banco, mas não são exibidos.
* Removida a coleta de Insights da Meta (conta, publicações, público e stories), o histórico diário próprio, o botão “Atualizar métricas agora” e a tarefa “Métricas” da Situação dos agendamentos.
* A permissão `instagram_manage_insights` (e `instagram_business_manage_insights` no modo Instagram) deixa de ser necessária; o token pode ser gerado só com `instagram_basic`, `instagram_manage_comments`, `pages_show_list` e `pages_read_engagement`.

= 1.4.0 =
* Stories: stories ativos (24h) sincronizados a cada 15 minutos com mídia local, anel no avatar do cabeçalho e visualizador em tela cheia acessível; atributo `stories` no shortcode, bloco, WPBakery e gerador; métricas de stories guardadas por 30 dias.
* Métricas completas: KPIs com comparação ao período anterior (alcance, visualizações, contas com engajamento, interações, taxa de engajamento, cliques no perfil, novos seguidores / deixaram de seguir), gráficos SVG de linha e barras, tabela de publicações ordenável com top 5, seções Stories, Público (demografia de seguidores e de quem interagiu, melhor horário) e No site do site (novo evento `story`).
* Coleta de Insights corrigida e ampliada conforme as respostas reais da API: totais diários (`metric_type=total_value`, um dia por chamada) acumulados no histórico próprio de até 400 dias, `profile_links_taps`, `follows_and_unfollows`, `engaged_audience_demographics`, recorte por país, `online_followers`, e métricas de todas as publicações em cache (diárias nos primeiros 7 dias, semanais depois).
* “Dados da Meta até {data}” e aviso de atraso de até 48h; pausa progressiva (1h → 24h) quando a Meta limita as consultas (#4/#17/#32/#613).
* Botões “Exportar CSV” (publicações ou série diária, sem dados pessoais) e “Atualizar métricas agora”.
* Configurações → Atualização automática: frequência das publicações (15 min, 30 min, 1 h, 2x/1x ao dia) e dos stories (15 min, 30 min, 1 h ou desligado), modo de execução “Cron do servidor” ou “Ao acessar o painel”, situação dos agendamentos (também na Moderação) com alerta de atraso, comando WP-CLI para o crontab e botão “Executar tarefas agendadas agora”.

= 1.3.0 =
* Múltiplas contas do Instagram (caches, imagens e ocultos por conta; conta padrão; atributo `conta`), com migração automática e idempotente dos dados da 1.2.
* Permissões próprias por papel (`wpig_manage`, `wpig_builder`, `wpig_analytics`, `wpig_moderate`) com padrão para `administrator` e `editor`.
* Métricas: Insights da Meta (conta, demografia e publicações), histórico diário próprio e estatísticas anônimas do feed no site (tabela `wpig_stats` + endpoint `wpig_track`).
* Novo painel: gerador de shortcode com pré-visualização, métricas, moderação, contas, configurações, permissões e ajuda.
* OAuth (modo Instagram) passa a solicitar `instagram_business_manage_insights`.

= 1.2.0 =
* Novo modo de conexão “Graph do Facebook” (API com login unificado, graph.facebook.com v23.0) com token de usuário do sistema que não expira; recomendado para apps novos da Meta.
* Descoberta automática da conta do Instagram via /me/accounts, ou ID informado manualmente.
* `appsecret_proof` em todas as chamadas do novo modo quando `WPIG_APP_SECRET` está definido; validade consultada via /debug_token.
* Tokens sem expiração: sem renovação nem alertas de expiração; o painel mostra “Não expira”.
* O modo Instagram (graph.instagram.com) continua disponível; tokens salvos em versões anteriores seguem funcionando.

= 1.1.0 =
* Versão inicial do plugin próprio para WordPress, substituindo plugins de terceiros.
