<?php
/**
 * Template: cabeçalho do perfil.
 *
 * Pode ser sobrescrito em {tema}/wp-instagram-feed/header.php.
 *
 * @var array $profile Perfil (username, name, avatar_url, followers_count, follows_count, media_count, biography, profile_url).
 * @var array $atts    Atributos normalizados (cabecalho = foto/nome/números; seguir = botão "Seguir no Instagram").
 * @var array $stories    Stories ativos (WPIG_Stories::get_active()); vazio = cabeçalho normal.
 * @var string $stories_id ID do visualizador de stories.
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

$wpig_initial = WPIG_Renderer::initial( $profile['username'] );
$wpig_stories = isset( $stories ) && is_array( $stories ) ? $stories : array();
$wpig_profile = ! isset( $atts['cabecalho'] ) || $atts['cabecalho'];
$wpig_follow  = isset( $atts['seguir'] ) ? (bool) $atts['seguir'] : $wpig_profile;
?>
<header class="wpig-header<?php echo $wpig_profile ? '' : ' wpig-header--follow-only'; ?>">
	<?php if ( $wpig_profile ) : ?>
	<?php if ( ! empty( $wpig_stories ) && ! empty( $stories_id ) ) : ?>
		<button type="button" class="wpig-header__avatar wpig-stories-ring" data-wpig-stories-open aria-haspopup="dialog" aria-controls="<?php echo esc_attr( $stories_id ); ?>" data-wpig-story-ids="<?php echo esc_attr( implode( ',', wp_list_pluck( $wpig_stories, 'id' ) ) ); ?>">
			<?php if ( ! empty( $profile['avatar_url'] ) ) : ?>
				<img src="<?php echo esc_url( $profile['avatar_url'] ); ?>" alt="" width="64" height="64" loading="lazy" decoding="async">
			<?php else : ?>
				<span class="wpig-avatar-fallback" aria-hidden="true"><?php echo esc_html( $wpig_initial ); ?></span>
			<?php endif; ?>
			<span class="wpig-sr">
				<?php
				/* translators: %s: nome de usuário. */
				echo esc_html( sprintf( __( 'Ver stories de @%s', 'wp-instagram-feed' ), $profile['username'] ) );
				?>
			</span>
		</button>
	<?php else : ?>
	<a class="wpig-header__avatar" href="<?php echo esc_url( $profile['profile_url'] ); ?>" target="_blank" rel="noopener noreferrer" tabindex="-1" aria-hidden="true">
		<?php if ( ! empty( $profile['avatar_url'] ) ) : ?>
			<img src="<?php echo esc_url( $profile['avatar_url'] ); ?>" alt="" width="64" height="64" loading="lazy" decoding="async">
		<?php else : ?>
			<span class="wpig-avatar-fallback"><?php echo esc_html( $wpig_initial ); ?></span>
		<?php endif; ?>
	</a>
	<?php endif; ?>
	<div class="wpig-header__info">
		<?php if ( ! empty( $profile['name'] ) ) : ?>
			<p class="wpig-header__name"><?php echo esc_html( $profile['name'] ); ?></p>
		<?php endif; ?>
		<p class="wpig-header__user">
			<a href="<?php echo esc_url( $profile['profile_url'] ); ?>" target="_blank" rel="noopener noreferrer">@<?php echo esc_html( $profile['username'] ); ?></a>
		</p>
		<?php if ( null !== $profile['media_count'] || null !== $profile['followers_count'] ) : ?>
			<ul class="wpig-header__stats">
				<?php if ( null !== $profile['media_count'] ) : ?>
					<li>
						<?php
						printf(
							/* translators: %s: número de publicações. */
							esc_html( _n( '%s publicação', '%s publicações', (int) $profile['media_count'], 'wp-instagram-feed' ) ),
							'<strong>' . esc_html( number_format_i18n( (int) $profile['media_count'] ) ) . '</strong>'
						);
						?>
					</li>
				<?php endif; ?>
				<?php if ( null !== $profile['followers_count'] ) : ?>
					<li>
						<?php
						printf(
							/* translators: %s: número de seguidores. */
							esc_html( _n( '%s seguidor', '%s seguidores', (int) $profile['followers_count'], 'wp-instagram-feed' ) ),
							'<strong>' . esc_html( number_format_i18n( (int) $profile['followers_count'] ) ) . '</strong>'
						);
						?>
					</li>
				<?php endif; ?>
			</ul>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	<?php if ( $wpig_follow ) : ?>
	<a class="wpig-btn wpig-btn--primary wpig-header__follow" href="<?php echo esc_url( $profile['profile_url'] ); ?>" target="_blank" rel="noopener noreferrer">
		<?php echo WPIG_Renderer::icon( 'instagram', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php esc_html_e( 'Seguir no Instagram', 'wp-instagram-feed' ); ?>
	</a>
	<?php endif; ?>
</header>
