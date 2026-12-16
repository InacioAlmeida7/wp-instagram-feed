<?php
/**
 * Template: visualizador de stories (estrutura preenchida pelo stories.js).
 *
 * Pode ser sobrescrito em {tema}/wp-instagram-feed/stories.php. Mantenha os
 * atributos data-wpig-st-* usados pelo JavaScript.
 *
 * @var string     $stories_id ID único do visualizador.
 * @var array|null $profile    Perfil.
 * @var array      $atts       Atributos normalizados.
 * @var array      $data       Dados para o JS (WPIG_Stories::viewer_data()).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

$wpig_user = $profile ? (string) $profile['username'] : '';
?>
<div id="<?php echo esc_attr( $stories_id ); ?>" class="wpig wpig-stories" role="dialog" aria-modal="true" aria-label="<?php /* translators: %s: nome de usuário. */ echo esc_attr( sprintf( __( 'Stories de @%s', 'wp-instagram-feed' ), $wpig_user ) ); ?>" data-wpig-stories="<?php echo esc_attr( wp_json_encode( $data ) ); ?>" hidden>
	<div class="wpig-stories__backdrop" data-wpig-st-close></div>

	<div class="wpig-stories__wrap">
		<button type="button" class="wpig-stories__nav wpig-stories__nav--prev" data-wpig-st-prev>
			<?php echo WPIG_Renderer::icon( 'prev', 22 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<span class="wpig-sr"><?php esc_html_e( 'Story anterior', 'wp-instagram-feed' ); ?></span>
		</button>

		<div class="wpig-stories__frame" data-wpig-st-frame tabindex="-1">
			<div class="wpig-stories__stage" data-wpig-st-stage></div>

			<div class="wpig-stories__top">
				<div class="wpig-stories__bars" data-wpig-st-bars aria-hidden="true"></div>
				<div class="wpig-stories__meta">
					<span class="wpig-stories__avatar" aria-hidden="true">
						<?php if ( $profile && ! empty( $profile['avatar_url'] ) ) : ?>
							<img src="<?php echo esc_url( $profile['avatar_url'] ); ?>" alt="" width="32" height="32" decoding="async">
						<?php else : ?>
							<span class="wpig-avatar-fallback"><?php echo esc_html( WPIG_Renderer::initial( $wpig_user ) ); ?></span>
						<?php endif; ?>
					</span>
					<span class="wpig-stories__user">@<?php echo esc_html( $wpig_user ); ?></span>
					<time class="wpig-stories__time" data-wpig-st-time></time>
					<span class="wpig-stories__tools">
						<button type="button" class="wpig-stories__tool" data-wpig-st-sound hidden aria-pressed="false">
							<svg class="wpig-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M4 9v6h4l5 4V5L8 9H4z"/><path data-on fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M16 8.5a5 5 0 0 1 0 7M18.5 6a8.5 8.5 0 0 1 0 12"/><path data-off fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M16 9l5 6M21 9l-5 6"/></svg>
							<span class="wpig-sr" data-wpig-st-sound-label><?php esc_html_e( 'Ativar som', 'wp-instagram-feed' ); ?></span>
						</button>
						<button type="button" class="wpig-stories__tool" data-wpig-st-pause aria-pressed="false">
							<svg class="wpig-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path data-pause fill="currentColor" d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/><path data-play fill="currentColor" d="M8 5.5v13a1 1 0 0 0 1.5.9l10.4-6.5a1 1 0 0 0 0-1.8L9.5 4.6A1 1 0 0 0 8 5.5z"/></svg>
							<span class="wpig-sr" data-wpig-st-pause-label><?php esc_html_e( 'Pausar', 'wp-instagram-feed' ); ?></span>
						</button>
						<button type="button" class="wpig-stories__tool" data-wpig-st-close>
							<?php echo WPIG_Renderer::icon( 'close', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<span class="wpig-sr"><?php esc_html_e( 'Fechar', 'wp-instagram-feed' ); ?></span>
						</button>
					</span>
				</div>
			</div>

			<p class="wpig-stories__notice" data-wpig-st-notice hidden></p>

			<div class="wpig-stories__foot">
				<a class="wpig-btn wpig-btn--light wpig-stories__link" href="<?php echo esc_url( $profile ? $profile['profile_url'] : 'https://www.instagram.com/' ); ?>" target="_blank" rel="noopener noreferrer" data-wpig-st-link>
					<?php echo WPIG_Renderer::icon( 'instagram', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php esc_html_e( 'Ver no Instagram', 'wp-instagram-feed' ); ?>
				</a>
			</div>

			<p class="wpig-sr" aria-live="polite" data-wpig-st-status></p>
		</div>

		<button type="button" class="wpig-stories__nav wpig-stories__nav--next" data-wpig-st-next>
			<?php echo WPIG_Renderer::icon( 'next', 22 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<span class="wpig-sr"><?php esc_html_e( 'Próximo story', 'wp-instagram-feed' ); ?></span>
		</button>
	</div>
</div>
