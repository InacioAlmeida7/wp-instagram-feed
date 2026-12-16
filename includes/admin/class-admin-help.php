<?php
/**
 * Página "Ajuda": guia de uso e seção técnica.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ajuda (qualquer capability do plugin; seção técnica só para wpig_manage).
 */
class WPIG_Admin_Help {

	public static function render() {
		WPIG_Admin_UI::open( WPIG_Admin::PAGE_HELP );
		$technical = WPIG_Admin::can( WPIG_Admin::CAP_MANAGE );

		echo '<div class="wpig-admin__row">';
		echo '<nav class="wpig-sidenav" aria-label="' . esc_attr__( 'Tópicos da ajuda', 'wp-instagram-feed' ) . '">';
		echo '<a href="#inicio" class="is-current">' . esc_html__( 'Primeiros passos', 'wp-instagram-feed' ) . '</a>';
		echo '<a href="#gerador">' . esc_html__( 'Colocar o feed numa página', 'wp-instagram-feed' ) . '</a>';
		echo '<a href="#moderacao">' . esc_html__( 'Esconder uma publicação', 'wp-instagram-feed' ) . '</a>';
		echo '<a href="#metricas">' . esc_html__( 'Entender as métricas', 'wp-instagram-feed' ) . '</a>';
		echo '<a href="#duvidas">' . esc_html__( 'Dúvidas comuns', 'wp-instagram-feed' ) . '</a>';
		if ( $technical ) {
			echo '<a href="#tecnico">' . esc_html__( 'Seção técnica (Administrador)', 'wp-instagram-feed' ) . '</a>';
		}
		echo '</nav><div class="wpig-admin__main wpig-help-page">';

		WPIG_Admin_UI::card_open( __( 'Primeiros passos', 'wp-instagram-feed' ), '', 'inicio' );
		echo '<p>' . esc_html__( 'Este plugin mostra as publicações do Instagram nas páginas do site. As fotos ficam salvas no próprio site e são atualizadas sozinhas a cada hora — você não precisa fazer nada para que posts novos apareçam.', 'wp-instagram-feed' ) . '</p>';
		echo '<ul class="wpig-steps">';
		if ( WPIG_Admin::can( WPIG_Admin::CAP_BUILDER ) ) {
			echo '<li><strong>' . esc_html__( 'Gerador de shortcode', 'wp-instagram-feed' ) . '</strong> — ' . esc_html__( 'monte o feed, veja como fica no computador e no celular e copie o código.', 'wp-instagram-feed' ) . '</li>';
		}
		if ( WPIG_Admin::can( WPIG_Admin::CAP_MODERATE ) ) {
			echo '<li><strong>' . esc_html__( 'Moderação', 'wp-instagram-feed' ) . '</strong> — ' . esc_html__( 'esconda do site publicações que não devem aparecer e peça uma atualização imediata.', 'wp-instagram-feed' ) . '</li>';
		}
		if ( WPIG_Admin::can( WPIG_Admin::CAP_ANALYTICS ) ) {
			echo '<li><strong>' . esc_html__( 'Métricas', 'wp-instagram-feed' ) . '</strong> — ' . esc_html__( 'veja quantas pessoas clicaram no feed pelo site (stories, publicações, Seguir, Ver no Instagram, Carregar mais).', 'wp-instagram-feed' ) . '</li>';
		}
		echo '</ul>';
		WPIG_Admin_UI::card_close();

		WPIG_Admin_UI::card_open( __( 'Colocar o feed numa página', 'wp-instagram-feed' ), '', 'gerador' );
		echo '<ol class="wpig-steps">';
		echo '<li>' . esc_html__( 'Abra Instagram → Gerador de shortcode.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Escolha a conta (normalmente “Conta padrão”), o formato (Grade ou Carrossel), a quantidade de fotos e as colunas.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Ligue ou desligue o que deve aparecer (texto, curtidas, comentários, botões). A pré-visualização à direita muda na hora.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Clique em “Celular” para conferir como fica numa tela pequena.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Clique em “Copiar shortcode” e cole o código na página:', 'wp-instagram-feed' ) . '<ul>';
		echo '<li><strong>WPBakery:</strong> ' . esc_html__( 'elemento “Texto” (ou “Shortcode”) → cole → salve. Ou use o elemento pronto “Feed do Instagram (WPIG)”.', 'wp-instagram-feed' ) . '</li>';
		echo '<li><strong>Gutenberg:</strong> ' . esc_html__( 'bloco “Feed do Instagram (WPIG)” ou bloco “Shortcode”.', 'wp-instagram-feed' ) . '</li>';
		echo '<li><strong>Elementor:</strong> ' . esc_html__( 'widget “Shortcode” → cole → Atualizar.', 'wp-instagram-feed' ) . '</li>';
		echo '</ul></li>';
		echo '<li>' . esc_html__( 'Salve/atualize a página e confira o resultado no site.', 'wp-instagram-feed' ) . '</li>';
		echo '</ol>';
		WPIG_Admin_UI::alert( 'info', esc_html__( 'Para mudar um feed que já está numa página, gere um código novo no Gerador e substitua o antigo.', 'wp-instagram-feed' ) );
		WPIG_Admin_UI::card_close();

		WPIG_Admin_UI::card_open( __( 'Esconder uma publicação do site', 'wp-instagram-feed' ), '', 'moderacao' );
		echo '<ol class="wpig-steps">';
		echo '<li>' . esc_html__( 'Abra Instagram → Moderação e escolha a conta, se houver mais de uma.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Ligue “Ocultar no site” na publicação desejada e clique em “Salvar alterações”.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Para ocultar um comentário, clique em “Comentários (N)” na publicação, ligue “Ocultar no site” no comentário ou resposta e salve.', 'wp-instagram-feed' ) . '</li>';
		echo '</ol>';
		echo '<p>' . esc_html__( 'A publicação some de todos os feeds do site, mas continua normalmente no Instagram. Para mostrá-la de novo, desligue a opção e salve.', 'wp-instagram-feed' ) . '</p>';
		echo '<p>' . esc_html__( 'Publicou algo agora e quer que apareça já? Use “Sincronizar agora” na mesma página.', 'wp-instagram-feed' ) . '</p>';
		WPIG_Admin_UI::card_close();

		WPIG_Admin_UI::card_open( __( 'Entender as métricas', 'wp-instagram-feed' ), '', 'metricas' );
		echo '<dl class="wpig-glossary">';
		$terms = array(
			__( 'Stories abertos', 'wp-instagram-feed' )             => __( 'cliques para ver os stories pelo site.', 'wp-instagram-feed' ),
			__( 'Publicações ampliadas', 'wp-instagram-feed' )       => __( 'cliques para exibir uma publicação com mais detalhes.', 'wp-instagram-feed' ),
			__( 'Cliques em Seguir', 'wp-instagram-feed' )           => __( 'cliques no botão “Seguir” pelo site.', 'wp-instagram-feed' ),
			__( 'Cliques em Ver no Instagram', 'wp-instagram-feed' ) => __( 'cliques que levaram a pessoa ao Instagram.', 'wp-instagram-feed' ),
			__( 'Carregar mais', 'wp-instagram-feed' )               => __( 'cliques para ver mais publicações no feed.', 'wp-instagram-feed' ),
		);
		foreach ( $terms as $term => $def ) {
			echo '<dt>' . esc_html( $term ) . '</dt><dd>' . esc_html( $def ) . '</dd>';
		}
		echo '</dl>';
		echo '<p class="wpig-small wpig-muted">' . esc_html__( 'Contamos apenas cliques feitos neste site. Não registramos quem clicou: os números são somados por dia, sem nenhum dado pessoal.', 'wp-instagram-feed' ) . '</p>';
		WPIG_Admin_UI::card_close();

		WPIG_Admin_UI::card_open( __( 'Dúvidas comuns', 'wp-instagram-feed' ), '', 'duvidas' );
		$faq = array(
			__( 'O feed não aparece na página.', 'wp-instagram-feed' )                => __( 'Confira se o código foi colado inteiro, com os colchetes [ ]. Se você estiver conectado como administrador, uma mensagem explica o motivo no lugar do feed.', 'wp-instagram-feed' ),
			__( 'Uma publicação nova não apareceu.', 'wp-instagram-feed' )          => __( 'O site atualiza a cada hora. Para adiantar, use “Sincronizar agora” na página Moderação.', 'wp-instagram-feed' ),
			__( 'Quero o feed de outra conta.', 'wp-instagram-feed' )               => __( 'Se a conta já estiver conectada, escolha-a no Gerador. Se não, peça ao administrador para conectá-la.', 'wp-instagram-feed' ),
			__( 'No celular aparecem menos colunas.', 'wp-instagram-feed' )         => __( 'É de propósito: em telas pequenas o feed usa 2 colunas (ou 1) para as fotos não ficarem minúsculas.', 'wp-instagram-feed' ),
		);
		foreach ( $faq as $q => $a ) {
			echo '<details class="wpig-details"><summary>' . esc_html( $q ) . '</summary><p>' . esc_html( $a ) . '</p></details>';
		}
		WPIG_Admin_UI::card_close();

		if ( $technical ) {
			self::render_technical();
		}

		echo '</div></div>';
		WPIG_Admin_UI::close();
	}

	/**
	 * Seção técnica (Administrador).
	 */
	private static function render_technical() {
		$atts = array(
			array( 'conta', '', __( 'Conta: @usuário ou ID numérico. Vazio = conta padrão.', 'wp-instagram-feed' ) ),
			array( 'posts', '9', __( 'Quantidade de publicações exibidas inicialmente (1 a 50).', 'wp-instagram-feed' ) ),
			array( 'colunas', '3', __( 'Colunas da grade (1 a 6). Reduzido automaticamente em telas menores.', 'wp-instagram-feed' ) ),
			array( 'layout', 'grid', __( '“grid” (grade) ou “carrossel”.', 'wp-instagram-feed' ) ),
			array( 'tempo', '5', __( 'Somente no carrossel: segundos entre cada avanço automático (0 a 60; 0 = desligado). Pausa ao passar o mouse, focar ou arrastar e não avança sozinho para quem prefere menos movimento.', 'wp-instagram-feed' ) ),
			array( 'cabecalho', 'sim', __( 'Cabeçalho do perfil: foto, nome, @usuário e números de publicações/seguidores.', 'wp-instagram-feed' ) ),
			array( 'seguir', 'sim', __( 'Botão “Seguir no Instagram” no topo. Se omitido, acompanha “cabecalho” (compatível com shortcodes antigos: cabecalho="nao" esconde os dois).', 'wp-instagram-feed' ) ),
			array( 'stories', 'sim', __( 'Anel de stories na foto do perfil (precisa de cabecalho="sim").', 'wp-instagram-feed' ) ),
			array( 'legenda', 'sim', __( 'Legenda truncada nos cards.', 'wp-instagram-feed' ) ),
			array( 'curtidas', 'sim', __( 'Número de curtidas.', 'wp-instagram-feed' ) ),
			array( 'comentarios', 'sim', __( 'Número de comentários e lista no lightbox.', 'wp-instagram-feed' ) ),
			array( 'lightbox', 'sim', __( 'Abre a publicação sobreposta ao clicar.', 'wp-instagram-feed' ) ),
			array( 'carregar_mais', 'sim', __( 'Botão “Carregar mais” (lê o cache local).', 'wp-instagram-feed' ) ),
			array( 'ver_mais', 'nao', __( 'Botão “Ver mais no Instagram” no rodapé.', 'wp-instagram-feed' ) ),
		);

		WPIG_Admin_UI::card_open( __( 'Seção técnica (Administrador)', 'wp-instagram-feed' ), __( 'Visível somente para quem gerencia o plugin.', 'wp-instagram-feed' ), 'tecnico' );

		echo '<h3 class="wpig-subtitle">' . esc_html__( 'Shortcode e atributos', 'wp-instagram-feed' ) . '</h3>';
		echo '<p><code class="wpig-code">[wp_instagram_feed conta="suaconta" posts="6" colunas="3" layout="carrossel" tempo="4" cabecalho="nao" seguir="sim"]</code></p>';
		echo '<div class="wpig-tablewrap"><table class="wpig-table"><thead><tr><th>' . esc_html__( 'Atributo', 'wp-instagram-feed' ) . '</th><th>' . esc_html__( 'Padrão', 'wp-instagram-feed' ) . '</th><th>' . esc_html__( 'Descrição', 'wp-instagram-feed' ) . '</th></tr></thead><tbody>';
		foreach ( $atts as $row ) {
			printf( '<tr><td><code>%s</code></td><td><code>%s</code></td><td>%s</td></tr>', esc_html( $row[0] ), esc_html( '' === $row[1] ? '—' : $row[1] ), esc_html( $row[2] ) );
		}
		echo '</tbody></table></div>';
		echo '<p class="wpig-small wpig-muted">' . esc_html__( 'Booleanos aceitam sim/não, yes/no, 1/0 ou true/false. Filtros: wpig_shortcode_atts, wpig_card_html, wpig_template_path. Templates podem ser sobrescritos em {tema}/wp-instagram-feed/.', 'wp-instagram-feed' ) . '</p>';

		echo '<h3 class="wpig-subtitle">' . esc_html__( 'Token de usuário do sistema (recomendado)', 'wp-instagram-feed' ) . '</h3>';
		echo '<ol>';
		echo '<li>' . esc_html__( 'business.facebook.com → Configurações do negócio → Usuários → Usuários do sistema → Adicionar (função Admin). Sugestão de nome: wp-instagram-feed-system.', 'wp-instagram-feed' ) . ' <a href="https://business.facebook.com/latest/settings/system_users" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Abrir Usuários do sistema', 'wp-instagram-feed' ) . '</a></li>';
		echo '<li>' . esc_html__( 'Em “Atribuir ativos”, atribua o app e TODAS as Páginas do Facebook e contas do Instagram do portfólio que o site possa usar. Assim, contas novas só precisam ser atribuídas a esse mesmo usuário — o token não precisa ser trocado.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( '“Gerar token”: escolha o app, expiração “Nunca” e as permissões instagram_basic, instagram_manage_comments, instagram_manage_insights (necessária para a aba Instagram das Métricas), pages_show_list e pages_read_engagement (business_management é opcional).', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Em Instagram → Contas, no cartão “Conexão com a Meta”, cole o token uma única vez. Ele fica salvo criptografado como token do sistema; depois disso, qualquer pessoa com acesso à página conecta contas novas com “Procurar contas novas”.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Se o token for revogado (erro 190, “token inválido”), gere um novo da mesma forma e use “Trocar token”: as contas já conectadas passam a usar o novo token (não duplicam).', 'wp-instagram-feed' ) . '</li>';
		echo '</ol>';

		echo '<h3 class="wpig-subtitle">' . esc_html__( 'Login do Instagram (apps antigos)', 'wp-instagram-feed' ) . '</h3>';
		echo '<p>' . esc_html__( 'Requer WPIG_APP_ID e WPIG_APP_SECRET no wp-config.php e a URI de redirecionamento cadastrada na Meta:', 'wp-instagram-feed' ) . '</p>';
		echo '<p><code class="wpig-code">' . esc_html( WPIG_Token::get_redirect_uri() ) . '</code></p>';
		echo '<p>' . esc_html__( 'Permissões: instagram_business_basic e instagram_business_manage_comments. O token vale 60 dias e é renovado semanalmente.', 'wp-instagram-feed' ) . '</p>';

		echo '<h3 class="wpig-subtitle">' . esc_html__( 'Agendamento (cron)', 'wp-instagram-feed' ) . '</h3>';
		echo '<ul>';
		echo '<li>' . esc_html__( 'Publicações (wpig_cron_sync): a cada 15 min, 30 min, 1 h (padrão), 2x ou 1x ao dia.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Stories (wpig_cron_stories): a cada 15 min (padrão), 30 min, 1 h ou desligado.', 'wp-instagram-feed' ) . '</li>';
		echo '<li>' . esc_html__( 'Renovação de token (wpig_cron_refresh): semanal.', 'wp-instagram-feed' ) . '</li>';
		echo '</ul>';
		echo '<p>' . esc_html__( 'Modo padrão “Automático pelas visitas” (recomendado neste servidor, onde DISABLE_WP_CRON está ativo e o wp-cron.php é bloqueado pelo login do site): quando uma página com feed (ou o painel do plugin) é aberta e há tarefa vencida, o navegador faz uma única chamada leve em segundo plano para admin-ajax.php?action=wpig_tick. O servidor responde na hora e roda as tarefas depois, sem atrasar a página, no máximo 1 vez a cada 5 minutos. Com poucas visitas a tarefa pode atrasar um pouco (só é marcada como “Atrasado” após 30 minutos).', 'wp-instagram-feed' ) . '</p>';
		echo '<p>' . esc_html__( 'Opcional — modo “Cron do servidor”: a equipe de infraestrutura roda os eventos pelo WP-CLI a cada 5 minutos:', 'wp-instagram-feed' ) . '</p>';
		echo '<pre class="wpig-pre">' . esc_html( WPIG_Cron::crontab_line() ) . '</pre>';
		echo '<p>' . esc_html__( 'Em multisite, uma linha por site que usa o plugin (trocando o --url) ou, para a rede inteira:', 'wp-instagram-feed' ) . '</p>';
		echo '<pre class="wpig-pre">' . esc_html( WPIG_Cron::crontab_network_line() ) . '</pre>';
		echo '<p>' . esc_html__( 'Modo “Ao acessar o painel” (alternativa): as tarefas vencidas rodam ao fim do carregamento de páginas do wp-admin por quem tem acesso ao plugin (no máximo 1x a cada 5 min).', 'wp-instagram-feed' ) . '</p>';

		echo '<h3 class="wpig-subtitle">' . esc_html__( 'Permissões do plugin', 'wp-instagram-feed' ) . '</h3>';
		echo '<ul>';
		echo '<li><code>wpig_manage</code> — ' . esc_html__( 'Contas, Configurações, Permissões, limpar cache e esta seção.', 'wp-instagram-feed' ) . '</li>';
		echo '<li><code>wpig_builder</code> — ' . esc_html__( 'Gerador de shortcode.', 'wp-instagram-feed' ) . '</li>';
		echo '<li><code>wpig_analytics</code> — ' . esc_html__( 'Métricas.', 'wp-instagram-feed' ) . '</li>';
		echo '<li><code>wpig_moderate</code> — ' . esc_html__( 'Moderação e “Sincronizar agora”.', 'wp-instagram-feed' ) . '</li>';
		echo '</ul>';
		WPIG_Admin_UI::card_close();
	}
}
