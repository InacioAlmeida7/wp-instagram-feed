<?php
/**
 * Página "Gerador de shortcode" com pré-visualização ao vivo.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Gerador de shortcode (capability wpig_builder).
 */
class WPIG_Admin_Builder {

	const NONCE = 'wpig_builder';

	public static function init() {
		add_action( 'wp_ajax_wpig_builder_preview', array( __CLASS__, 'ajax_preview' ) );
	}

	/**
	 * Opções booleanas do formulário: atributo => array( rótulo, ajuda ).
	 *
	 * @return array
	 */
	public static function toggles() {
		return array(
			'cabecalho'     => array( __( 'Cabeçalho do perfil', 'wp-instagram-feed' ), __( 'Mostra a foto, o nome, o @ e os números de publicações e seguidores acima das fotos.', 'wp-instagram-feed' ) ),
			'seguir'        => array( __( 'Botão “Seguir no Instagram”', 'wp-instagram-feed' ), __( 'Mostra o botão que abre o perfil para o visitante seguir. Funciona com ou sem o cabeçalho do perfil.', 'wp-instagram-feed' ) ),
			'stories'       => array( __( 'Mostrar stories (quando houver)', 'wp-instagram-feed' ), __( 'Quando a conta publicar stories (que duram 24 horas), a foto do perfil ganha um anel colorido; ao clicar, os stories abrem em tela cheia. Sem stories, o cabeçalho fica normal. Precisa do cabeçalho do perfil ligado.', 'wp-instagram-feed' ) ),
			'legenda'       => array( __( 'Texto das publicações (legenda)', 'wp-instagram-feed' ), __( 'Mostra o começo do texto abaixo de cada foto, com “ver mais” para ler o restante.', 'wp-instagram-feed' ) ),
			'curtidas'      => array( __( 'Número de curtidas', 'wp-instagram-feed' ), __( 'Mostra quantas pessoas curtiram cada publicação.', 'wp-instagram-feed' ) ),
			'comentarios'   => array( __( 'Comentários', 'wp-instagram-feed' ), __( 'Mostra quantos comentários cada publicação tem e a lista de comentários ao abrir a foto.', 'wp-instagram-feed' ) ),
			'lightbox'      => array( __( 'Abrir a publicação em tela cheia', 'wp-instagram-feed' ), __( 'Ao clicar na foto, ela abre ampliada sobre a página, com texto completo e comentários. Desligado, o clique leva direto ao Instagram.', 'wp-instagram-feed' ) ),
			'carregar_mais' => array( __( 'Botão “Carregar mais”', 'wp-instagram-feed' ), __( 'Permite ao visitante ver mais publicações sem sair da página.', 'wp-instagram-feed' ) ),
			'ver_mais'      => array( __( 'Botão “Ver mais no Instagram”', 'wp-instagram-feed' ), __( 'Mostra no fim do feed um botão que abre o perfil no Instagram.', 'wp-instagram-feed' ) ),
		);
	}

	public static function enqueue() {
		$ver = defined( 'WPIG_VERSION' ) ? WPIG_VERSION : '1.3.0';
		wp_enqueue_script( 'wpig-builder', WPIG_URL . 'assets/js/builder.js', array( 'wpig-admin' ), $ver, true );

		$accounts = array();
		foreach ( WPIG_Admin_UI::accounts() as $acc ) {
			$accounts[] = array(
				'id'        => $acc['id'],
				'value'     => '' !== $acc['username'] ? $acc['username'] : $acc['id'],
				'isDefault' => $acc['is_default'],
			);
		}

		wp_localize_script(
			'wpig-builder',
			'wpigBuilder',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE ),
				'tag'      => class_exists( 'WPIG_Shortcode' ) ? WPIG_Shortcode::TAG : 'wp_instagram_feed',
				'defaults' => class_exists( 'WPIG_Shortcode' ) ? WPIG_Shortcode::defaults() : array(),
				'accounts' => $accounts,
				'feedCss'  => add_query_arg( 'ver', $ver, WPIG_URL . 'assets/css/feed.css' ),
				'feedJs'   => add_query_arg( 'ver', $ver, WPIG_URL . 'assets/js/feed.js' ),
				'storiesCss' => add_query_arg( 'ver', $ver, WPIG_URL . 'assets/css/stories.css' ),
				'storiesJs'  => add_query_arg( 'ver', $ver, WPIG_URL . 'assets/js/stories.js' ),
				'feedData' => array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'i18n'    => class_exists( 'WPIG_Renderer' ) && method_exists( 'WPIG_Renderer', 'i18n' ) ? WPIG_Renderer::i18n() : array(),
				),
				'i18n'     => array(
					'loading' => __( 'Atualizando…', 'wp-instagram-feed' ),
					'ready'   => __( 'Atualizado', 'wp-instagram-feed' ),
					'error'   => __( 'Não foi possível atualizar a pré-visualização. Tente de novo em instantes.', 'wp-instagram-feed' ),
					'title'   => __( 'Pré-visualização do feed', 'wp-instagram-feed' ),
				),
			)
		);
	}

	/**
	 * AJAX: HTML real do feed para a pré-visualização.
	 */
	public static function ajax_preview() {
		if ( ! WPIG_Admin::can( WPIG_Admin::CAP_BUILDER ) ) {
			wp_send_json_error( array( 'message' => __( 'Sem permissão.', 'wp-instagram-feed' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		$raw  = isset( $_POST['atts'] ) && is_array( $_POST['atts'] ) ? wp_unslash( $_POST['atts'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalizado abaixo.
		$atts = array();
		foreach ( array_keys( WPIG_Shortcode::defaults() ) as $key ) {
			if ( isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ) {
				$atts[ $key ] = sanitize_text_field( (string) $raw[ $key ] );
			}
		}
		$norm    = WPIG_Shortcode::normalize_atts( $atts );
		$account = WPIG_Renderer::resolve_account( $norm['conta'] );

		$count = class_exists( 'WPIG_Repository' ) ? (int) WPIG_Repository::count_media( $account ) : 0;
		if ( $count < 1 ) {
			wp_send_json_success(
				array(
					'empty'   => true,
					'html'    => '',
					'message' => '' === $account
						? __( 'Nenhuma conta do Instagram está conectada. Peça ao administrador para conectar a conta na página “Contas”.', 'wp-instagram-feed' )
						: __( 'Esta conta ainda não tem publicações salvas no site. Use “Sincronizar agora” na página Moderação ou aguarde a próxima atualização automática.', 'wp-instagram-feed' ),
				)
			);
		}

		$html = WPIG_Renderer::render( $atts, array( 'preview' => true ) );
		wp_send_json_success(
			array(
				'empty'   => '' === trim( $html ),
				'html'    => $html,
				'message' => '' === trim( $html ) ? __( 'Não há publicações para mostrar com estas opções.', 'wp-instagram-feed' ) : '',
			)
		);
	}

	/**
	 * Página.
	 */
	public static function render() {
		$accounts = WPIG_Admin_UI::accounts();
		$defaults = WPIG_Shortcode::defaults();
		$tag      = WPIG_Shortcode::TAG;

		WPIG_Admin_UI::open( WPIG_Admin::PAGE_BUILDER, array(), 'wpig-admin--builder' );

		if ( empty( $accounts ) ) {
			WPIG_Admin_UI::alert(
				'warning',
				esc_html__( 'Nenhuma conta do Instagram está conectada ainda. Você pode montar o feed agora, mas a pré-visualização só mostrará fotos depois que um administrador conectar a conta.', 'wp-instagram-feed' )
			);
		}
		?>
		<div class="wpig-builder" data-wpig-builder>
			<div class="wpig-admin__row">
				<form class="wpig-builder__form" data-wpig-builder-form onsubmit="return false;" novalidate>

					<?php WPIG_Admin_UI::card_open( __( '1. Qual conta?', 'wp-instagram-feed' ), __( 'De qual perfil do Instagram vêm as publicações.', 'wp-instagram-feed' ) ); ?>
						<label class="wpig-field">
							<span><?php esc_html_e( 'Conta do Instagram', 'wp-instagram-feed' ); ?></span>
							<select name="conta" data-default="">
								<?php
								$default_name = '';
								foreach ( $accounts as $acc ) {
									if ( $acc['is_default'] ) {
										$default_name = WPIG_Admin_UI::account_name( $acc );
									}
								}
								?>
								<option value="">
									<?php
									echo esc_html(
										'' !== $default_name
											/* translators: %s: conta */
											? sprintf( __( 'Conta padrão (%s)', 'wp-instagram-feed' ), $default_name )
											: __( 'Conta padrão', 'wp-instagram-feed' )
									);
									?>
								</option>
								<?php foreach ( $accounts as $acc ) : ?>
									<option value="<?php echo esc_attr( '' !== $acc['username'] ? $acc['username'] : $acc['id'] ); ?>"><?php echo esc_html( WPIG_Admin_UI::account_name( $acc ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<?php echo WPIG_Admin_UI::help( __( 'Use “Conta padrão” na maioria dos casos. Se o administrador trocar a conta padrão, o feed acompanha automaticamente.', 'wp-instagram-feed' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php WPIG_Admin_UI::card_close(); ?>

					<?php WPIG_Admin_UI::card_open( __( '2. Como organizar', 'wp-instagram-feed' ), __( 'Quantidade de fotos e formato do feed.', 'wp-instagram-feed' ) ); ?>
						<fieldset class="wpig-choice">
							<legend><?php esc_html_e( 'Formato', 'wp-instagram-feed' ); ?></legend>
							<div class="wpig-choice__grid">
								<label class="wpig-choice__card">
									<input type="radio" name="layout" value="grid" data-default="grid" checked>
									<span class="wpig-choice__map wpig-choice__map--grid" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
									<span class="wpig-choice__label"><?php esc_html_e( 'Grade', 'wp-instagram-feed' ); ?></span>
									<span class="wpig-choice__desc"><?php esc_html_e( 'Fotos lado a lado, em linhas', 'wp-instagram-feed' ); ?></span>
								</label>
								<label class="wpig-choice__card">
									<input type="radio" name="layout" value="carrossel" data-default="grid">
									<span class="wpig-choice__map wpig-choice__map--carousel" aria-hidden="true"><i></i><i></i><i></i></span>
									<span class="wpig-choice__label"><?php esc_html_e( 'Carrossel', 'wp-instagram-feed' ); ?></span>
									<span class="wpig-choice__desc"><?php esc_html_e( 'Uma faixa que passa sozinha, com setas e arrastar', 'wp-instagram-feed' ); ?></span>
								</label>
							</div>
						</fieldset>

						<div class="wpig-builder__tempo" data-wpig-show-for="carrossel" hidden>
							<label class="wpig-field">
								<span><?php esc_html_e( 'Tempo do carrossel (segundos)', 'wp-instagram-feed' ); ?></span>
								<input type="number" name="tempo" min="0" max="60" step="1" value="5" data-default="5" class="wpig-input wpig-input--sm">
							</label>
							<?php echo WPIG_Admin_UI::help( __( 'De quanto em quanto tempo o carrossel passa para a próxima foto (0 a 60). Use 0 para ele não passar sozinho. Ele pausa quando o visitante passa o mouse ou arrasta, e volta ao início ao chegar no fim. Também dá para arrastar as fotos com o mouse ou o dedo.', 'wp-instagram-feed' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>

						<label class="wpig-field">
							<span><?php esc_html_e( 'Quantidade de publicações', 'wp-instagram-feed' ); ?></span>
							<span class="wpig-range">
								<input type="range" min="1" max="50" step="1" value="<?php echo esc_attr( $defaults['posts'] ); ?>" data-wpig-mirror="posts" aria-hidden="true" tabindex="-1">
								<input type="number" name="posts" min="1" max="50" step="1" value="<?php echo esc_attr( $defaults['posts'] ); ?>" data-default="<?php echo esc_attr( $defaults['posts'] ); ?>" class="wpig-input wpig-input--sm">
							</span>
						</label>
						<?php echo WPIG_Admin_UI::help( __( 'Quantas fotos aparecem quando a página abre. Dica: use um múltiplo do número de colunas (ex.: 6 ou 9 para 3 colunas).', 'wp-instagram-feed' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

						<fieldset class="wpig-field">
							<legend><?php esc_html_e( 'Colunas (no computador)', 'wp-instagram-feed' ); ?></legend>
							<div class="wpig-pills wpig-pills--segmented">
								<?php for ( $i = 1; $i <= 6; $i++ ) : ?>
									<label class="wpig-pill">
										<input type="radio" name="colunas" value="<?php echo (int) $i; ?>" data-default="<?php echo esc_attr( $defaults['colunas'] ); ?>"<?php checked( (string) $i, (string) $defaults['colunas'] ); ?>>
										<span><?php echo (int) $i; ?></span>
									</label>
								<?php endfor; ?>
							</div>
						</fieldset>
						<?php echo WPIG_Admin_UI::help( __( 'No celular o feed se ajusta sozinho para 2 colunas (ou 1, se você escolher 1).', 'wp-instagram-feed' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php WPIG_Admin_UI::card_close(); ?>

					<?php WPIG_Admin_UI::card_open( __( '3. O que mostrar', 'wp-instagram-feed' ), __( 'Ligue ou desligue cada parte do feed.', 'wp-instagram-feed' ) ); ?>
						<ul class="wpig-toggles">
							<?php foreach ( self::toggles() as $key => $def ) : ?>
								<?php $wpig_def = '' === (string) $defaults[ $key ] ? 'sim' : (string) $defaults[ $key ]; ?>
								<li>
									<label class="wpig-toggle">
										<input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="sim" data-default="<?php echo esc_attr( $wpig_def ); ?>"<?php checked( WPIG_Shortcode::to_bool( $wpig_def ) ); ?>>
										<span class="wpig-toggle__track" aria-hidden="true"></span>
										<span class="wpig-toggle__text">
											<strong><?php echo esc_html( $def[0] ); ?></strong>
											<small><?php echo esc_html( $def[1] ); ?></small>
										</span>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
						<p class="wpig-card__actions">
							<button type="button" class="wpig-btn wpig-btn--ghost wpig-btn--sm" data-wpig-reset><?php esc_html_e( 'Voltar ao padrão', 'wp-instagram-feed' ); ?></button>
						</p>
					<?php WPIG_Admin_UI::card_close(); ?>
				</form>

				<aside class="wpig-preview" data-wpig-preview aria-label="<?php esc_attr_e( 'Pré-visualização', 'wp-instagram-feed' ); ?>">
					<div class="wpig-preview__card">
						<div class="wpig-preview__bar">
							<strong><?php esc_html_e( 'Pré-visualização', 'wp-instagram-feed' ); ?></strong>
							<span class="wpig-chip" data-wpig-preview-status role="status" aria-live="polite"></span>
							<div class="wpig-preview__devices" role="group" aria-label="<?php esc_attr_e( 'Tamanho da tela', 'wp-instagram-feed' ); ?>">
								<button type="button" class="wpig-pill is-current" data-device="desktop" aria-pressed="true"><?php echo WPIG_Admin_UI::icon( 'desktop', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Computador', 'wp-instagram-feed' ); ?></button>
								<button type="button" class="wpig-pill" data-device="mobile" aria-pressed="false"><?php echo WPIG_Admin_UI::icon( 'phone', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Celular', 'wp-instagram-feed' ); ?></button>
							</div>
							<button type="button" class="wpig-preview__close" data-wpig-preview-close aria-label="<?php esc_attr_e( 'Fechar pré-visualização', 'wp-instagram-feed' ); ?>">&times;</button>
						</div>
						<div class="wpig-preview__body">
							<div class="wpig-preview__stage" data-wpig-stage>
								<div class="wpig-preview__frame" data-wpig-frame>
									<iframe title="<?php esc_attr_e( 'Pré-visualização do feed', 'wp-instagram-feed' ); ?>" data-wpig-iframe loading="eager"></iframe>
								</div>
							</div>
						</div>
						<p class="wpig-preview__foot">
							<span><?php esc_html_e( 'É só uma prévia: nada muda no site até você colar o código numa página.', 'wp-instagram-feed' ); ?></span>
						</p>
					</div>
				</aside>
			</div>

			<?php WPIG_Admin_UI::card_open( __( '4. Copie o código e cole na página', 'wp-instagram-feed' ), __( 'O código abaixo já tem todas as escolhas que você fez. Ele é chamado de “shortcode”.', 'wp-instagram-feed' ), 'wpig-code-card' ); ?>
				<div class="wpig-codebox">
					<label class="screen-reader-text" for="wpig-shortcode"><?php esc_html_e( 'Shortcode gerado', 'wp-instagram-feed' ); ?></label>
					<input type="text" id="wpig-shortcode" class="wpig-codebox__input" readonly value="<?php echo esc_attr( '[' . $tag . ']' ); ?>" data-wpig-shortcode>
					<button type="button" class="wpig-btn wpig-btn--primary" data-wpig-copy="#wpig-shortcode"><?php echo WPIG_Admin_UI::icon( 'copy', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span data-wpig-copy-label><?php esc_html_e( 'Copiar shortcode', 'wp-instagram-feed' ); ?></span></button>
				</div>
				<div class="wpig-howto">
					<div class="wpig-howto__item">
						<h3><?php esc_html_e( 'No WPBakery', 'wp-instagram-feed' ); ?></h3>
						<ol>
							<li><?php esc_html_e( 'Abra a página e clique em “Editar com WPBakery”.', 'wp-instagram-feed' ); ?></li>
							<li><?php esc_html_e( 'Clique em “+” e escolha o elemento “Texto” (ou “Shortcode”).', 'wp-instagram-feed' ); ?></li>
							<li><?php esc_html_e( 'Cole o código, salve o elemento e clique em “Atualizar”.', 'wp-instagram-feed' ); ?></li>
						</ol>
						<p class="wpig-muted"><?php esc_html_e( 'Também há o elemento pronto “Feed do Instagram (WPIG)”, com as mesmas opções.', 'wp-instagram-feed' ); ?></p>
					</div>
					<div class="wpig-howto__item">
						<h3><?php esc_html_e( 'No editor de blocos (Gutenberg)', 'wp-instagram-feed' ); ?></h3>
						<ol>
							<li><?php esc_html_e( 'Clique em “+” e procure “Feed do Instagram (WPIG)”.', 'wp-instagram-feed' ); ?></li>
							<li><?php esc_html_e( 'Ajuste as opções na barra lateral direita.', 'wp-instagram-feed' ); ?></li>
						</ol>
						<p class="wpig-muted"><?php esc_html_e( 'Ou use o bloco “Shortcode” e cole o código.', 'wp-instagram-feed' ); ?></p>
					</div>
					<div class="wpig-howto__item">
						<h3><?php esc_html_e( 'No Elementor', 'wp-instagram-feed' ); ?></h3>
						<ol>
							<li><?php esc_html_e( 'Arraste o widget “Shortcode” para a página.', 'wp-instagram-feed' ); ?></li>
							<li><?php esc_html_e( 'Cole o código no campo do widget e clique em “Atualizar”.', 'wp-instagram-feed' ); ?></li>
						</ol>
					</div>
				</div>
			<?php WPIG_Admin_UI::card_close(); ?>

			<div class="wpig-savebar wpig-savebar--code">
				<code class="wpig-savebar__code" data-wpig-shortcode-mirror><?php echo esc_html( '[' . $tag . ']' ); ?></code>
				<button type="button" class="wpig-btn wpig-btn--primary" data-wpig-copy="#wpig-shortcode"><?php echo WPIG_Admin_UI::icon( 'copy', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span data-wpig-copy-label><?php esc_html_e( 'Copiar shortcode', 'wp-instagram-feed' ); ?></span></button>
			</div>

			<button type="button" class="wpig-preview__open" data-wpig-preview-open hidden><?php echo WPIG_Admin_UI::icon( 'eye', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Mostrar pré-visualização', 'wp-instagram-feed' ); ?></button>
		</div>
		<?php
		WPIG_Admin_UI::close();
	}
}
