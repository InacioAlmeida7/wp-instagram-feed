<?php
/**
 * Template: lightbox (estrutura vazia preenchida pelo feed.js com textContent).
 *
 * Pode ser sobrescrito em {tema}/wp-instagram-feed/lightbox.php. Mantenha os
 * atributos data-wpig-lb-* usados pelo JavaScript.
 *
 * @var string     $lightbox_id ID único.
 * @var array|null $profile     Perfil.
 * @var array      $atts        Atributos normalizados.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

$wpig_username = $profile ? $profile['username'] : '';
?>
<div id="<?php echo esc_attr( $lightbox_id ); ?>" class="wpig wpig-lightbox" role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr( $lightbox_id ); ?>-title" hidden>
	<div class="wpig-lightbox__backdrop" data-wpig-lb-close></div>

	<button type="button" class="wpig-lightbox__nav wpig-lightbox__nav--prev" data-wpig-lb-prev>
		<?php echo WPIG_Renderer::icon( 'prev', 26 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<span class="wpig-sr"><?php esc_html_e( 'Publicação anterior', 'wp-instagram-feed' ); ?></span>
	</button>

	<div class="wpig-lightbox__dialog">
		<div class="wpig-lightbox__media" data-wpig-lb-media>
			<div class="wpig-lightbox__stage" data-wpig-lb-stage></div>

			<button type="button" class="wpig-lightbox__child wpig-lightbox__child--prev" data-wpig-lb-child-prev hidden>
				<?php echo WPIG_Renderer::icon( 'prev', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span class="wpig-sr"><?php esc_html_e( 'Imagem anterior', 'wp-instagram-feed' ); ?></span>
			</button>
			<button type="button" class="wpig-lightbox__child wpig-lightbox__child--next" data-wpig-lb-child-next hidden>
				<?php echo WPIG_Renderer::icon( 'next', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span class="wpig-sr"><?php esc_html_e( 'Próxima imagem', 'wp-instagram-feed' ); ?></span>
			</button>
			<div class="wpig-lightbox__dots" data-wpig-lb-dots aria-hidden="true" hidden></div>
			<p class="wpig-sr" aria-live="polite" data-wpig-lb-child-status></p>

			<a class="wpig-btn wpig-btn--light wpig-lightbox__watch" data-wpig-lb-watch href="#" target="_blank" rel="noopener noreferrer" hidden>
				<?php echo WPIG_Renderer::icon( 'video', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php esc_html_e( 'Assistir no Instagram', 'wp-instagram-feed' ); ?>
			</a>
		</div>

		<div class="wpig-lightbox__panel">
			<div class="wpig-lightbox__head">
				<?php if ( $profile ) : ?>
					<span class="wpig-lightbox__avatar" aria-hidden="true">
						<?php if ( ! empty( $profile['avatar_url'] ) ) : ?>
							<img src="<?php echo esc_url( $profile['avatar_url'] ); ?>" alt="" width="36" height="36" loading="lazy" decoding="async">
						<?php else : ?>
							<span class="wpig-avatar-fallback"><?php echo esc_html( WPIG_Renderer::initial( $wpig_username ) ); ?></span>
						<?php endif; ?>
					</span>
					<h2 class="wpig-lightbox__title" id="<?php echo esc_attr( $lightbox_id ); ?>-title">
						<a href="<?php echo esc_url( $profile['profile_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $wpig_username ); ?></a>
						<span class="wpig-sr" data-wpig-lb-title-extra></span>
					</h2>
					<a class="wpig-lightbox__follow" href="<?php echo esc_url( $profile['profile_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Seguir', 'wp-instagram-feed' ); ?></a>
				<?php else : ?>
					<h2 class="wpig-lightbox__title" id="<?php echo esc_attr( $lightbox_id ); ?>-title">
						<?php esc_html_e( 'Publicação do Instagram', 'wp-instagram-feed' ); ?>
						<span class="wpig-sr" data-wpig-lb-title-extra></span>
					</h2>
				<?php endif; ?>
				<button type="button" class="wpig-lightbox__close" data-wpig-lb-close>
					<?php echo WPIG_Renderer::icon( 'close', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span class="wpig-sr"><?php esc_html_e( 'Fechar', 'wp-instagram-feed' ); ?></span>
				</button>
			</div>

			<div class="wpig-lightbox__scroll" data-wpig-lb-scroll tabindex="-1">
				<p class="wpig-lightbox__caption" data-wpig-lb-caption></p>
				<time class="wpig-lightbox__time" data-wpig-lb-time></time>

				<?php if ( $atts['comentarios'] ) : ?>
					<section class="wpig-lightbox__comments" aria-labelledby="<?php echo esc_attr( $lightbox_id ); ?>-comments">
						<h3 class="wpig-lightbox__comments-title" id="<?php echo esc_attr( $lightbox_id ); ?>-comments"><?php esc_html_e( 'Comentários', 'wp-instagram-feed' ); ?></h3>
						<ul class="wpig-comments" data-wpig-lb-comments></ul>
						<p class="wpig-lightbox__status" data-wpig-lb-status></p>
					</section>
				<?php endif; ?>
			</div>

			<div class="wpig-lightbox__foot">
				<div class="wpig-lightbox__stats">
					<?php if ( $atts['curtidas'] ) : ?>
						<span class="wpig-lightbox__stat" data-wpig-lb-likes>
							<?php echo WPIG_Renderer::icon( 'heart', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<span data-wpig-lb-likes-text></span>
						</span>
					<?php endif; ?>
					<?php if ( $atts['comentarios'] ) : ?>
						<span class="wpig-lightbox__stat" data-wpig-lb-comments-count>
							<?php echo WPIG_Renderer::icon( 'comment', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<span data-wpig-lb-comments-text></span>
						</span>
					<?php endif; ?>
					<span class="wpig-lightbox__counter" data-wpig-lb-counter></span>
				</div>
				<a class="wpig-btn wpig-btn--primary wpig-lightbox__permalink" data-wpig-lb-permalink href="#" target="_blank" rel="noopener noreferrer">
					<?php echo WPIG_Renderer::icon( 'instagram', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php esc_html_e( 'Ver no Instagram', 'wp-instagram-feed' ); ?>
				</a>
			</div>
		</div>
	</div>

	<button type="button" class="wpig-lightbox__nav wpig-lightbox__nav--next" data-wpig-lb-next>
		<?php echo WPIG_Renderer::icon( 'next', 26 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<span class="wpig-sr"><?php esc_html_e( 'Próxima publicação', 'wp-instagram-feed' ); ?></span>
	</button>
</div>
