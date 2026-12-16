<?php
/**
 * Página "Moderação": ocultar publicações e comentários por conta e "Sincronizar agora".
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Moderação (capability wpig_moderate).
 */
class WPIG_Admin_Moderation {

	const COMMENT_NONCE   = 'wpig_comment_moderation';
	const COMMENT_MAX     = 50;
	const HIDDEN_PER_PAGE = 20;

	public static function init() {
		add_action( 'wp_ajax_wpig_comment_search', array( __CLASS__, 'ajax_comment_search' ) );
		add_action( 'wp_ajax_wpig_comment_toggle', array( __CLASS__, 'ajax_comment_toggle' ) );
	}

	/**
	 * Conta enviada no POST (validada).
	 *
	 * @param string $back Página de retorno em caso de erro.
	 * @return string
	 */
	private static function posted_account( $back ) {
		$id = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $id || ! WPIG_Admin_UI::account( $id ) ) {
			WPIG_Admin::redirect( $back, 'error', __( 'Conta não encontrada.', 'wp-instagram-feed' ) );
		}
		return $id;
	}

	public static function action_sync_now() {
		$back = isset( $_POST['back'] ) ? sanitize_key( wp_unslash( $_POST['back'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$back = in_array( $back, array( WPIG_Admin::PAGE_ACCOUNTS, WPIG_Admin::PAGE_MODERATION ), true ) ? $back : WPIG_Admin::PAGE_MODERATION;
		$id   = self::posted_account( $back );
		$args = WPIG_Admin::PAGE_MODERATION === $back ? array( 'conta' => $id ) : array();

		$result = WPIG_Sync::run( true, $id );
		if ( ! is_wp_error( $result ) && class_exists( 'WPIG_Stories' ) && WPIG_Cron::stories_enabled() ) {
			WPIG_Stories::sync( $id );
		}
		if ( is_wp_error( $result ) ) {
			WPIG_Admin::redirect( $back, 'error', $result->get_error_message(), $args );
		}
		WPIG_Admin::redirect( $back, 'success', WPIG_Admin_Accounts::sync_summary( $id ), $args );
	}

	public static function action_save_hidden() {
		$id     = self::posted_account( WPIG_Admin::PAGE_MODERATION );
		$posted = isset( $_POST['wpig_hidden'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['wpig_hidden'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$shown = array();
		foreach ( WPIG_Repository::get_all_media( $id ) as $post ) {
			$shown[ (string) $post['id'] ] = true;
		}

		// Mantém ocultas as publicações que não estão mais no cache (podem voltar numa sincronização).
		$hidden = array();
		foreach ( WPIG_Repository::get_hidden_ids( $id ) as $old ) {
			if ( ! isset( $shown[ (string) $old ] ) ) {
				$hidden[] = (string) $old;
			}
		}
		foreach ( $posted as $media_id ) {
			if ( isset( $shown[ $media_id ] ) ) {
				$hidden[] = $media_id;
			}
		}

		WPIG_Repository::set_hidden_ids( $id, array_values( array_unique( $hidden ) ) );

		$count = count( array_intersect( array_keys( $shown ), $hidden ) );
		WPIG_Admin::redirect(
			WPIG_Admin::PAGE_MODERATION,
			'success',
			/* translators: %d: quantidade */
			sprintf( _n( 'Moderação salva: %d publicação oculta no site.', 'Moderação salva: %d publicações ocultas no site.', $count, 'wp-instagram-feed' ), $count ),
			array( 'conta' => $id )
		);
	}

	public static function render() {
		$account = WPIG_Admin_UI::requested_account();
		WPIG_Admin_UI::open( WPIG_Admin::PAGE_MODERATION );

		if ( '' === $account ) {
			WPIG_Admin_UI::alert( 'info', esc_html__( 'Nenhuma conta do Instagram está conectada. Peça ao administrador para conectar a conta.', 'wp-instagram-feed' ) );
			WPIG_Admin_UI::close();
			return;
		}

		$acc    = WPIG_Admin_UI::account( $account );
		$media  = WPIG_Repository::get_all_media( $account );
		$hidden = array_flip( array_map( 'strval', WPIG_Repository::get_hidden_ids( $account ) ) );

		echo '<div class="wpig-toolbar">';
		WPIG_Admin_UI::account_switcher( WPIG_Admin::PAGE_MODERATION, $account );
		echo '<p class="wpig-toolbar__info">' . esc_html(
			sprintf(
				/* translators: 1: conta, 2: tempo */
				__( '%1$s · atualizada %2$s', 'wp-instagram-feed' ),
				WPIG_Admin_UI::account_name( $acc ),
				WPIG_Admin_UI::ago( $acc['last_sync'] )
			)
		) . '</p>';
		WPIG_Admin_UI::action_form(
			'sync_now',
			__( 'Sincronizar agora', 'wp-instagram-feed' ),
			'wpig-btn',
			'',
			array(
				'account' => $account,
				'back'    => WPIG_Admin::PAGE_MODERATION,
			)
		);
		echo '</div>';
		echo WPIG_Admin_UI::help( __( '“Sincronizar agora” busca no Instagram as publicações mais recentes desta conta. Normalmente isso acontece sozinho, na frequência definida em Configurações → Atualização automática.', 'wp-instagram-feed' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		WPIG_Admin_UI::card_open( __( 'Situação dos agendamentos', 'wp-instagram-feed' ) );
		WPIG_Admin_UI::cron_status( WPIG_Admin::PAGE_MODERATION, true );
		WPIG_Admin_UI::card_close();

		if ( empty( $media ) ) {
			WPIG_Admin_UI::card_open( __( 'Publicações', 'wp-instagram-feed' ) );
			echo '<p class="wpig-empty">' . esc_html__( 'Ainda não há publicações salvas para esta conta. Clique em “Sincronizar agora”.', 'wp-instagram-feed' ) . '</p>';
			WPIG_Admin_UI::card_close();
			WPIG_Admin_UI::close();
			return;
		}

		$hidden_count = 0;
		foreach ( $media as $post ) {
			if ( isset( $hidden[ (string) $post['id'] ] ) ) {
				++$hidden_count;
			}
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpig-mod-form" data-wpig-dirty-form>';
		echo '<input type="hidden" name="action" value="wpig_save_hidden">';
		echo '<input type="hidden" name="account" value="' . esc_attr( $account ) . '">';
		wp_nonce_field( 'wpig_save_hidden' );

		WPIG_Admin_UI::card_open( __( 'Publicações', 'wp-instagram-feed' ), __( 'Ligue “Ocultar no site” nas publicações que não devem aparecer no feed. Elas continuam no Instagram normalmente.', 'wp-instagram-feed' ) );
		echo '<ul class="wpig-mod-grid">';
		foreach ( $media as $post ) {
			$pid     = (string) $post['id'];
			$is_hid  = isset( $hidden[ $pid ] );
			$field   = 'wpig-hide-' . $pid;
			$thumb   = self::thumb_url( $post['image'] );
			$caption = wp_html_excerpt( (string) $post['caption'], 90, '…' );
			?>
			<li class="wpig-mod-item<?php echo $is_hid ? ' is-hidden' : ''; ?>">
				<div class="wpig-mod-item__media">
					<?php if ( '' !== $thumb ) : ?>
						<img src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy" width="240" height="240">
					<?php endif; ?>
					<span class="wpig-mod-item__badge"><?php echo WPIG_Admin_UI::icon( 'eye-off', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Oculta', 'wp-instagram-feed' ); ?></span>
				</div>
				<div class="wpig-mod-item__body">
					<p class="wpig-mod-item__caption"><?php echo esc_html( '' !== $caption ? $caption : __( '(sem legenda)', 'wp-instagram-feed' ) ); ?></p>
					<p class="wpig-mod-item__meta">
						<?php echo esc_html( $post['timestamp'] ? wp_date( get_option( 'date_format' ), (int) $post['timestamp'] ) : '' ); ?>
						· <a href="<?php echo esc_url( $post['permalink'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Ver no Instagram', 'wp-instagram-feed' ); ?></a>
					</p>
					<label class="wpig-toggle wpig-toggle--sm" for="<?php echo esc_attr( $field ); ?>">
						<input type="checkbox" id="<?php echo esc_attr( $field ); ?>" name="wpig_hidden[]" value="<?php echo esc_attr( $pid ); ?>"<?php checked( $is_hid ); ?> data-wpig-hide>
						<span class="wpig-toggle__track" aria-hidden="true"></span>
						<span class="wpig-toggle__text"><strong><?php esc_html_e( 'Ocultar no site', 'wp-instagram-feed' ); ?></strong></span>
					</label>
				</div>
			</li>
			<?php
		}
		echo '</ul>';
		WPIG_Admin_UI::card_close();

		echo '<div class="wpig-savebar">';
		echo '<span class="wpig-savebar__info" data-wpig-hidden-count data-template="' . esc_attr__( '%d oculta(s) de %d', 'wp-instagram-feed' ) . '" data-total="' . (int) count( $media ) . '">' . esc_html( sprintf( /* translators: 1: ocultas, 2: total */ __( '%1$d oculta(s) de %2$d', 'wp-instagram-feed' ), $hidden_count, count( $media ) ) ) . '</span>';
		echo '<span class="wpig-chip wpig-chip--yellow" data-wpig-dirty hidden>' . esc_html__( 'Alterações não salvas', 'wp-instagram-feed' ) . '</span>';
		echo '<button type="submit" class="wpig-btn wpig-btn--primary">' . esc_html__( 'Salvar alterações', 'wp-instagram-feed' ) . '</button>';
		echo '</div>';
		echo '</form>';

		self::render_comment_moderation( $account );

		WPIG_Admin_UI::close();
	}

	/* ------------------------------------------------------------------ */
	/* Ocultar comentários (busca)                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Texto normalizado para busca (sem acentos, minúsculo).
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	public static function normalize( $text ) {
		$text = remove_accents( (string) $text );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Todos os comentários e respostas em cache da conta.
	 *
	 * @param string $account Conta.
	 * @return array comment_id => item
	 */
	public static function comment_index( $account ) {
		$out = array();
		foreach ( WPIG_Repository::get_all_media( $account ) as $post ) {
			$media_id = (string) $post['id'];
			$thumb    = self::thumb_url( isset( $post['image'] ) ? $post['image'] : array() );
			$link     = isset( $post['permalink'] ) ? (string) $post['permalink'] : '';
			foreach ( WPIG_Repository::get_comments( $media_id, $account, true ) as $c ) {
				$rows = array( array( $c, false ) );
				foreach ( $c['replies'] as $r ) {
					$rows[] = array( $r, true );
				}
				foreach ( $rows as $row ) {
					$item = $row[0];
					$cid  = (string) $item['id'];
					if ( '' === $cid ) {
						continue;
					}
					$out[ $cid ] = array(
						'id'        => $cid,
						'media_id'  => $media_id,
						'thumb'     => $thumb,
						'permalink' => $link,
						'username'  => (string) $item['username'],
						'text'      => (string) $item['text'],
						'timestamp' => (int) $item['timestamp'],
						'reply'     => $row[1],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Texto escapado com o primeiro trecho encontrado dentro de <mark>.
	 *
	 * @param string $text   Texto original.
	 * @param string $needle Busca já normalizada.
	 * @return string HTML seguro.
	 */
	public static function highlight( $text, $needle ) {
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) || '' === $needle ) {
			return esc_html( $text );
		}
		$norm = '';
		$map  = array(); // Byte do texto normalizado => índice do caractere original.
		foreach ( $chars as $i => $ch ) {
			$n = self::normalize( $ch );
			for ( $k = 0, $len = strlen( $n ); $k < $len; $k++ ) {
				$map[] = $i;
			}
			$norm .= $n;
		}
		$pos = strpos( $norm, $needle );
		if ( false === $pos ) {
			return esc_html( $text );
		}
		$start = $map[ $pos ];
		$end   = $map[ $pos + strlen( $needle ) - 1 ];
		return esc_html( implode( '', array_slice( $chars, 0, $start ) ) )
			. '<mark>' . esc_html( implode( '', array_slice( $chars, $start, $end - $start + 1 ) ) ) . '</mark>'
			. esc_html( implode( '', array_slice( $chars, $end + 1 ) ) );
	}

	/**
	 * Item pronto para o JS.
	 *
	 * @param array  $item   Item do índice.
	 * @param array  $hidden comment_id => true.
	 * @param string $needle Busca normalizada.
	 * @return array
	 */
	private static function comment_payload( array $item, array $hidden, $needle = '' ) {
		$ts = (int) $item['timestamp'];
		return array(
			'id'        => $item['id'],
			'thumb'     => esc_url_raw( $item['thumb'] ),
			'permalink' => esc_url_raw( $item['permalink'] ),
			'username'  => $item['username'],
			'html'      => self::highlight( $item['text'], $needle ),
			'date'      => $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '',
			'reply'     => (bool) $item['reply'],
			'hidden'    => isset( $hidden[ $item['id'] ] ),
		);
	}

	/**
	 * Valida permissão, nonce e conta das requisições AJAX.
	 *
	 * @return string Conta.
	 */
	private static function ajax_guard() {
		if ( ! WPIG_Admin::can( WPIG_Admin::CAP_MODERATE ) ) {
			wp_send_json_error( array( 'message' => __( 'Sem permissão.', 'wp-instagram-feed' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::COMMENT_NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Sessão expirada. Recarregue a página.', 'wp-instagram-feed' ) ), 403 );
		}
		$account = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : '';
		if ( '' === $account || ! WPIG_Admin_UI::account( $account ) ) {
			wp_send_json_error( array( 'message' => __( 'Conta não encontrada.', 'wp-instagram-feed' ) ), 400 );
		}
		return $account;
	}

	public static function ajax_comment_search() {
		$account     = self::ajax_guard();
		$query       = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$needle  = self::normalize( trim( $query ) );
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $needle, 'UTF-8' ) : strlen( $needle ) ) < 2 ) {
			wp_send_json_success( array( 'items' => array(), 'total' => 0, 'more' => false ) );
		}

		$hidden = WPIG_Repository::get_hidden_comments( $account );
		$items  = array();
		$total  = 0;
		foreach ( self::comment_index( $account ) as $item ) {
			if ( false === strpos( self::normalize( $item['text'] ), $needle ) ) {
				continue;
			}
			++$total;
			if ( count( $items ) < self::COMMENT_MAX ) {
				$items[] = self::comment_payload( $item, $hidden, $needle );
			}
		}
		wp_send_json_success(
			array(
				'items' => $items,
				'total' => $total,
				'more'  => $total > self::COMMENT_MAX,
			)
		);
	}

	public static function ajax_comment_toggle() {
		$account = self::ajax_guard();
		$cid     = isset( $_POST['comment'] ) ? WPIG_Repository::clean_comment_id( wp_unslash( $_POST['comment'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$hide    = isset( $_POST['hide'] ) && '1' === (string) $_POST['hide']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $cid ) {
			wp_send_json_error( array( 'message' => __( 'Comentário inválido.', 'wp-instagram-feed' ) ), 400 );
		}
		$hidden = WPIG_Repository::get_hidden_comments( $account );
		$index  = self::comment_index( $account );
		if ( $hide ) {
			if ( ! isset( $index[ $cid ] ) ) {
				wp_send_json_error( array( 'message' => __( 'Comentário não encontrado.', 'wp-instagram-feed' ) ), 404 );
			}
			$hidden[ $cid ] = true;
		} else {
			unset( $hidden[ $cid ] );
		}
		WPIG_Repository::set_hidden_comments( $account, array_keys( $hidden ) );
		wp_send_json_success(
			array(
				'id'           => $cid,
				'hidden'       => $hide,
				'item'         => isset( $index[ $cid ] ) ? self::comment_payload( $index[ $cid ], $hidden ) : null,
				'hidden_count' => count( $hidden ),
				'message'      => $hide ? __( 'Comentário ocultado no site.', 'wp-instagram-feed' ) : __( 'Comentário visível no site novamente.', 'wp-instagram-feed' ),
			)
		);
	}

	/**
	 * Seção "Ocultar comentários": busca + lista dos ocultos.
	 *
	 * @param string $account Conta.
	 */
	private static function render_comment_moderation( $account ) {
		$hidden = WPIG_Repository::get_hidden_comments( $account );
		$index  = self::comment_index( $account );
		$ids    = array_keys( $hidden );
		$total  = count( $ids );
		$pages  = max( 1, (int) ceil( $total / self::HIDDEN_PER_PAGE ) );
		$page   = isset( $_GET['cpag'] ) ? max( 1, min( $pages, absint( $_GET['cpag'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slice  = array_slice( $ids, ( $page - 1 ) * self::HIDDEN_PER_PAGE, self::HIDDEN_PER_PAGE );

		WPIG_Admin_UI::card_open( __( 'Ocultar comentários', 'wp-instagram-feed' ), __( 'Pesquise por palavras do texto do comentário ou da resposta (o nome do autor não entra na busca) e clique em “Ocultar” para retirá-lo do site. Ele continua no Instagram normalmente.', 'wp-instagram-feed' ) );
		echo '<div class="wpig-csearch" data-wpig-comment-search'
			. ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"'
			. ' data-nonce="' . esc_attr( wp_create_nonce( self::COMMENT_NONCE ) ) . '"'
			. ' data-account="' . esc_attr( $account ) . '">';
		echo '<label class="wpig-csearch__label" for="wpig-csearch-q">' . esc_html__( 'Buscar comentário', 'wp-instagram-feed' ) . '</label>';
		echo '<input type="search" id="wpig-csearch-q" class="wpig-csearch__input" autocomplete="off" placeholder="' . esc_attr__( 'Digite ao menos 2 letras do texto do comentário…', 'wp-instagram-feed' ) . '" aria-describedby="wpig-csearch-status" data-wpig-csearch-input>';
		echo '<p id="wpig-csearch-status" class="wpig-csearch__status" role="status" aria-live="polite" data-wpig-csearch-status></p>';
		echo '<ul class="wpig-clist" data-wpig-csearch-results></ul>';

		echo '<h3 class="wpig-csearch__title">' . sprintf(
			/* translators: %s: quantidade */
			esc_html__( 'Comentários ocultos (%s)', 'wp-instagram-feed' ),
			'<span data-wpig-hidden-comments-count>' . (int) $total . '</span>'
		) . '</h3>';
		echo '<p class="wpig-empty" data-wpig-hidden-empty' . ( $total ? ' hidden' : '' ) . '>' . esc_html__( 'Nenhum comentário oculto.', 'wp-instagram-feed' ) . '</p>';
		echo '<ul class="wpig-clist" data-wpig-hidden-list>';
		foreach ( $slice as $cid ) {
			if ( isset( $index[ $cid ] ) ) {
				$p = self::comment_payload( $index[ $cid ], $hidden );
			} else {
				$p = array(
					'id'        => $cid,
					'thumb'     => '',
					'permalink' => '',
					'username'  => '',
					'html'      => esc_html__( '(comentário fora do cache atual)', 'wp-instagram-feed' ),
					'date'      => '',
					'reply'     => false,
					'hidden'    => true,
				);
			}
			self::comment_row( $p );
		}
		echo '</ul>';
		if ( $pages > 1 ) {
			echo '<nav class="wpig-pager" aria-label="' . esc_attr__( 'Páginas de comentários ocultos', 'wp-instagram-feed' ) . '">';
			echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				array(
					'base'      => esc_url_raw( add_query_arg( 'cpag', '%#%' ) ),
					'format'    => '',
					'current'   => $page,
					'total'     => $pages,
					'prev_text' => esc_html__( '« Anterior', 'wp-instagram-feed' ),
					'next_text' => esc_html__( 'Próxima »', 'wp-instagram-feed' ),
				)
			);
			echo '</nav>';
		}
		echo '</div>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Linha de comentário (mesma estrutura gerada pelo admin.js).
	 *
	 * @param array $p Payload de comment_payload().
	 */
	private static function comment_row( array $p ) {
		echo '<li class="wpig-citem' . ( $p['hidden'] ? ' is-hidden' : '' ) . '" data-cid="' . esc_attr( $p['id'] ) . '">';
		if ( '' !== $p['thumb'] ) {
			echo '<img class="wpig-citem__thumb" src="' . esc_url( $p['thumb'] ) . '" alt="" loading="lazy" width="48" height="48">';
		} else {
			echo '<span class="wpig-citem__thumb" aria-hidden="true"></span>';
		}
		echo '<div class="wpig-citem__body"><p class="wpig-citem__text">';
		if ( '' !== $p['username'] ) {
			echo '<strong>@' . esc_html( $p['username'] ) . '</strong> ';
		}
		echo $p['html'] . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado em highlight().
		if ( '' !== $p['date'] ) {
			echo '<p class="wpig-citem__meta">' . esc_html( $p['date'] ) . '</p>';
		}
		echo '</div>';
		echo '<button type="button" class="wpig-btn wpig-btn--sm" data-wpig-ctoggle data-hide="' . ( $p['hidden'] ? '0' : '1' ) . '">' . esc_html( $p['hidden'] ? __( 'Mostrar', 'wp-instagram-feed' ) : __( 'Ocultar', 'wp-instagram-feed' ) ) . '</button>';
		echo '</li>';
	}

	/**
	 * Miniatura (640px do srcset quando existir).
	 *
	 * @param array $image Imagem.
	 * @return string
	 */
	private static function thumb_url( $image ) {
		$image = is_array( $image ) ? $image : array();
		if ( ! empty( $image['srcset'] ) ) {
			$first = explode( ' ', trim( (string) $image['srcset'] ) );
			if ( '' !== $first[0] ) {
				return $first[0];
			}
		}
		return isset( $image['url'] ) ? (string) $image['url'] : '';
	}
}
