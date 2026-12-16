<?php
/**
 * Template: contêiner do feed.
 *
 * Pode ser sobrescrito em {tema}/wp-instagram-feed/feed.php.
 *
 * Variáveis disponíveis:
 *
 * @var string     $feed_id       ID único do feed.
 * @var string     $classes       Classes CSS do contêiner.
 * @var array      $atts          Atributos normalizados (posts, colunas, layout, tempo, legenda, curtidas, comentarios, cabecalho, seguir, carregar_mais, ver_mais, lightbox).
 * @var array|null $profile       Perfil (username, name, avatar_url, followers_count, media_count, profile_url...).
 * @var string     $header_html   HTML do cabeçalho (já escapado).
 * @var string     $cards_html    HTML dos cards (já escapado).
 * @var string     $lightbox_html HTML do lightbox (já escapado).
 * @var bool       $has_more      Há mais publicações no cache.
 * @var string     $config_json   Configuração do feed para o JS (JSON).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

$wpig_is_carousel = ( 'carousel' === $atts['layout'] );
?>
<div id="<?php echo esc_attr( $feed_id ); ?>" class="<?php echo esc_attr( $classes ); ?>" style="--wpig-cols: <?php echo (int) $atts['colunas']; ?>;" data-wpig-config="<?php echo esc_attr( $config_json ); ?>">
	<?php echo $header_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado no template header.php. ?>

	<div class="wpig-body">
		<?php if ( $wpig_is_carousel ) : ?>
			<button type="button" class="wpig-carousel-btn wpig-carousel-btn--prev" data-wpig-scroll="-1" data-wpig-js hidden aria-controls="<?php echo esc_attr( $feed_id ); ?>-list">
				<?php echo WPIG_Renderer::icon( 'prev', 22 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span class="wpig-sr"><?php esc_html_e( 'Publicações anteriores', 'wp-instagram-feed' ); ?></span>
			</button>
		<?php endif; ?>

		<ul id="<?php echo esc_attr( $feed_id ); ?>-list" class="wpig-grid"<?php echo $wpig_is_carousel ? ' tabindex="0" aria-label="' . esc_attr__( 'Publicações do Instagram', 'wp-instagram-feed' ) . '"' : ''; ?>>
			<?php echo $cards_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado no template card.php. ?>
		</ul>

		<?php if ( $wpig_is_carousel ) : ?>
			<button type="button" class="wpig-carousel-btn wpig-carousel-btn--next" data-wpig-scroll="1" data-wpig-js hidden aria-controls="<?php echo esc_attr( $feed_id ); ?>-list">
				<?php echo WPIG_Renderer::icon( 'next', 22 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span class="wpig-sr"><?php esc_html_e( 'Próximas publicações', 'wp-instagram-feed' ); ?></span>
			</button>
		<?php endif; ?>
	</div>

	<?php if ( $has_more || ( $atts['ver_mais'] && $profile ) ) : ?>
		<div class="wpig-footer">
			<?php if ( $has_more ) : ?>
				<button type="button" class="wpig-btn wpig-btn--secondary wpig-load-more" data-wpig-load-more data-wpig-js hidden>
					<?php esc_html_e( 'Carregar mais', 'wp-instagram-feed' ); ?>
				</button>
			<?php endif; ?>
			<?php if ( $atts['ver_mais'] && $profile ) : ?>
				<a class="wpig-btn wpig-btn--primary wpig-view-more" href="<?php echo esc_url( $profile['profile_url'] ); ?>" target="_blank" rel="noopener noreferrer">
					<?php echo WPIG_Renderer::icon( 'instagram', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php esc_html_e( 'Ver mais no Instagram', 'wp-instagram-feed' ); ?>
				</a>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<p class="wpig-sr" aria-live="polite" data-wpig-live></p>

	<?php echo $lightbox_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado no template lightbox.php. ?>
</div>
