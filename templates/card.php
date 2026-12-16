<?php
/**
 * Template: card de uma publicação.
 *
 * Pode ser sobrescrito em {tema}/wp-instagram-feed/card.php.
 * Para o lightbox funcionar, mantenha: classe "wpig-card", o link com
 * [data-wpig-open] e o <script class="wpig-card__data">.
 *
 * @var array $card Dados preparados (id, type, permalink, caption, caption_short, is_truncated, alt,
 *                  image{url,width,height,srcset,webp}, sizes, likes(int|null), comments, time_ago,
 *                  datetime, date_title, username, children_count, json).
 * @var array $atts Atributos normalizados.
 * @var array $item Post bruto do Repository.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

$wpig_img = $card['image'];
?>
<li class="wpig-item">
	<article class="wpig-card wpig-card--<?php echo esc_attr( strtolower( $card['type'] ) ); ?>" data-wpig-id="<?php echo esc_attr( $card['id'] ); ?>">
		<a class="wpig-card__media" href="<?php echo esc_url( $card['permalink'] ); ?>" target="_blank" rel="noopener noreferrer" data-wpig-open>
			<?php if ( '' !== $wpig_img['url'] ) : ?>
				<picture>
					<?php if ( '' !== $wpig_img['webp'] ) : ?>
						<source type="image/webp" srcset="<?php echo esc_url( $wpig_img['webp'] ); ?>">
					<?php endif; ?>
					<img src="<?php echo esc_url( $wpig_img['url'] ); ?>"
						<?php if ( '' !== $wpig_img['srcset'] ) : ?>
							srcset="<?php echo esc_attr( $wpig_img['srcset'] ); ?>" sizes="<?php echo esc_attr( $card['sizes'] ); ?>"
						<?php endif; ?>
						<?php if ( $wpig_img['width'] && $wpig_img['height'] ) : ?>
							width="<?php echo (int) $wpig_img['width']; ?>" height="<?php echo (int) $wpig_img['height']; ?>"
						<?php endif; ?>
						alt="<?php echo esc_attr( $card['alt'] ); ?>" loading="lazy" decoding="async">
				</picture>
			<?php else : ?>
				<span class="wpig-card__placeholder"><?php echo esc_html( $card['alt'] ); ?></span>
			<?php endif; ?>

			<?php if ( 'VIDEO' === $card['type'] ) : ?>
				<span class="wpig-card__badge" title="<?php esc_attr_e( 'Vídeo', 'wp-instagram-feed' ); ?>">
					<?php echo WPIG_Renderer::icon( 'video', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span class="wpig-sr"><?php esc_html_e( 'Vídeo', 'wp-instagram-feed' ); ?></span>
				</span>
			<?php elseif ( 'CAROUSEL_ALBUM' === $card['type'] ) : ?>
				<span class="wpig-card__badge" title="<?php esc_attr_e( 'Álbum', 'wp-instagram-feed' ); ?>">
					<?php echo WPIG_Renderer::icon( 'carousel', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span class="wpig-sr"><?php esc_html_e( 'Álbum com várias imagens', 'wp-instagram-feed' ); ?></span>
				</span>
			<?php endif; ?>
		</a>

		<div class="wpig-card__body">
			<?php if ( $atts['legenda'] && '' !== trim( $card['caption'] ) ) : ?>
				<p class="wpig-card__caption">
					<span class="wpig-card__caption-short"><?php echo esc_html( $card['caption_short'] ); ?></span>
					<?php if ( $card['is_truncated'] ) : ?>
						<span class="wpig-card__caption-full" hidden><?php echo esc_html( $card['caption'] ); ?></span>
						<button type="button" class="wpig-more" aria-expanded="false" data-wpig-more data-wpig-js hidden><?php esc_html_e( 'ver mais', 'wp-instagram-feed' ); ?></button>
					<?php endif; ?>
				</p>
			<?php endif; ?>

			<p class="wpig-card__meta">
				<?php if ( $atts['curtidas'] && null !== $card['likes'] ) : ?>
					<span class="wpig-card__stat wpig-card__likes">
						<?php echo WPIG_Renderer::icon( 'heart', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( WPIG_Renderer::number( $card['likes'] ) ); ?></span>
						<span class="wpig-sr"><?php echo esc_html( _n( 'curtida', 'curtidas', (int) $card['likes'], 'wp-instagram-feed' ) ); ?></span>
					</span>
				<?php endif; ?>
				<?php if ( $atts['comentarios'] ) : ?>
					<span class="wpig-card__stat wpig-card__comments">
						<?php echo WPIG_Renderer::icon( 'comment', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( WPIG_Renderer::number( $card['comments'] ) ); ?></span>
						<span class="wpig-sr"><?php echo esc_html( _n( 'comentário', 'comentários', (int) $card['comments'], 'wp-instagram-feed' ) ); ?></span>
					</span>
				<?php endif; ?>
				<?php if ( '' !== $card['time_ago'] ) : ?>
					<time class="wpig-card__time" datetime="<?php echo esc_attr( $card['datetime'] ); ?>" title="<?php echo esc_attr( $card['date_title'] ); ?>"><?php echo esc_html( $card['time_ago'] ); ?></time>
				<?php endif; ?>
			</p>
		</div>

		<script type="application/json" class="wpig-card__data"><?php echo $card['json']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON com JSON_HEX_TAG/AMP/APOS/QUOT. ?></script>
	</article>
</li>
