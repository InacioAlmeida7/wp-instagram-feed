<?php
/**
 * Página "Métricas" com três sub-abas (?aba=portal|instagram|unificado):
 * - Portal: impressões e cliques anônimos no feed do site (tabela wpig_stats);
 * - Instagram: totais agregados da Meta (Insights) guardados no histórico próprio;
 * - Unificado: as duas fontes lado a lado.
 * Exportação CSV por aba (admin-post wpig_metrics_export) e "Atualizar dados do Instagram"
 * (admin-post wpig_insights_refresh).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

/**
 * Métricas (capability wpig_analytics).
 */
class WPIG_Admin_Metrics {

	const PERIODS = array( 7, 30, 90 );
	const TABS    = array( 'portal', 'instagram', 'unificado' );

	/**
	 * Sub-abas: slug => [rótulo, descrição curta].
	 *
	 * @return array
	 */
	private static function tabs() {
		return array(
			'portal'    => array( __( 'Portal', 'wp-instagram-feed' ), __( 'Impressões e cliques no feed deste site', 'wp-instagram-feed' ) ),
			'instagram' => array( __( 'Instagram', 'wp-instagram-feed' ), __( 'Totais da Meta (Insights)', 'wp-instagram-feed' ) ),
			'unificado' => array( __( 'Unificado', 'wp-instagram-feed' ), __( 'Portal × Instagram no mesmo período', 'wp-instagram-feed' ) ),
		);
	}

	/**
	 * Cliques do portal: evento => [rótulo, explicação].
	 *
	 * @return array
	 */
	private static function events() {
		return array(
			'story'     => array( __( 'Stories abertos', 'wp-instagram-feed' ), __( 'Cliques para ver os stories pelo site.', 'wp-instagram-feed' ) ),
			'open'      => array( __( 'Publicações ampliadas', 'wp-instagram-feed' ), __( 'Cliques para exibir uma publicação com mais detalhes.', 'wp-instagram-feed' ) ),
			'follow'    => array( __( 'Cliques em Seguir', 'wp-instagram-feed' ), __( 'Cliques no botão “Seguir” pelo site.', 'wp-instagram-feed' ) ),
			'instagram' => array( __( 'Cliques em Ver no Instagram', 'wp-instagram-feed' ), __( 'Cliques em “Ver no Instagram” pelo site.', 'wp-instagram-feed' ) ),
			'more'      => array( __( 'Carregar mais', 'wp-instagram-feed' ), __( 'Cliques em “Carregar mais” para ver mais publicações.', 'wp-instagram-feed' ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Formatação                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Data curta.
	 *
	 * @param string $ymd Y-m-d.
	 * @return string
	 */
	private static function date_label( $ymd ) {
		$ts = strtotime( $ymd . ' 12:00:00' );
		return false === $ts ? (string) $ymd : date_i18n( get_option( 'date_format' ), $ts );
	}

	/**
	 * Número (ou "—" quando não há dado).
	 *
	 * @param int|null $value Valor.
	 * @return string
	 */
	private static function num( $value ) {
		return null === $value ? '—' : number_format_i18n( (int) $value );
	}

	/**
	 * Percentual (ou "—").
	 *
	 * @param float|null $value Valor.
	 * @return string
	 */
	private static function pct( $value ) {
		return null === $value ? '—' : number_format_i18n( (float) $value, 1 ) . '%';
	}

	/**
	 * Variação em relação ao período anterior (▲/▼).
	 *
	 * @param float|null $delta Variação %.
	 * @param string     $none  Texto quando não há base de comparação.
	 * @return string HTML.
	 */
	private static function delta( $delta, $none = '' ) {
		if ( null === $delta ) {
			return '<span class="wpig-delta wpig-delta--none">' . esc_html( '' !== $none ? $none : __( 'sem dados no período anterior', 'wp-instagram-feed' ) ) . '</span>';
		}
		$delta = (float) $delta;
		if ( 0.0 === $delta ) {
			return '<span class="wpig-delta">= ' . esc_html__( 'igual ao período anterior', 'wp-instagram-feed' ) . '</span>';
		}
		$up   = $delta > 0;
		$text = ( $up ? '▲ +' : '▼ ' ) . number_format_i18n( $delta, 1 ) . '%';
		/* translators: %s: variação percentual */
		$sr = sprintf( $up ? __( 'aumento de %s em relação ao período anterior', 'wp-instagram-feed' ) : __( 'queda de %s em relação ao período anterior', 'wp-instagram-feed' ), number_format_i18n( abs( $delta ), 1 ) . '%' );
		return '<span class="wpig-delta wpig-delta--' . ( $up ? 'up' : 'down' ) . '"><span aria-hidden="true">' . esc_html( $text ) . '</span> <span class="wpig-delta__vs" aria-hidden="true">' . esc_html__( 'vs. período anterior', 'wp-instagram-feed' ) . '</span><span class="screen-reader-text">' . esc_html( $sr ) . '</span></span>';
	}

	/**
	 * Cartão de KPI.
	 *
	 * @param string $label Rótulo.
	 * @param string $value Valor formatado.
	 * @param string $extra HTML extra (já escapado), ex.: variação.
	 * @param string $help  Explicação.
	 * @param string $class Classe extra.
	 */
	private static function kpi( $label, $value, $extra = '', $help = '', $class = '' ) {
		echo '<div class="wpig-kpi' . ( '' !== $class ? ' ' . esc_attr( $class ) : '' ) . '">';
		echo '<p class="wpig-kpi__label">' . esc_html( $label ) . '</p>';
		echo '<p class="wpig-kpi__value">' . esc_html( $value ) . '</p>';
		if ( '' !== $extra ) {
			echo '<p class="wpig-kpi__delta">' . $extra . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( '' !== $help ) {
			echo '<p class="wpig-kpi__note">' . esc_html( $help ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * URL da página mantendo conta, período e aba.
	 *
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 * @param string $tab     Aba.
	 * @return string
	 */
	private static function url( $account, $days, $tab ) {
		return WPIG_Admin::page_url(
			WPIG_Admin::PAGE_METRICS,
			array(
				'conta'   => $account,
				'periodo' => $days,
				'aba'     => $tab,
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Página                                                              */
	/* ------------------------------------------------------------------ */

	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$account = WPIG_Admin_UI::requested_account();
		$days    = isset( $_GET['periodo'] ) ? absint( $_GET['periodo'] ) : 30;
		$days    = in_array( $days, self::PERIODS, true ) ? $days : 30;
		$tab     = isset( $_GET['aba'] ) ? sanitize_key( wp_unslash( $_GET['aba'] ) ) : 'portal';
		$tab     = in_array( $tab, self::TABS, true ) ? $tab : 'portal';
		// phpcs:enable

		WPIG_Admin_UI::open( WPIG_Admin::PAGE_METRICS );

		if ( '' === $account || ! class_exists( 'WPIG_Analytics' ) ) {
			WPIG_Admin_UI::alert( 'info', esc_html__( 'Nenhuma conta do Instagram está conectada, então ainda não há métricas.', 'wp-instagram-feed' ) );
			WPIG_Admin_UI::close();
			return;
		}

		self::render_tabs( $account, $days, $tab );
		self::render_toolbar( $account, $days, $tab );

		if ( 'instagram' === $tab ) {
			self::render_instagram( $account, $days );
		} elseif ( 'unificado' === $tab ) {
			self::render_unified( $account, $days );
		} else {
			self::render_portal( $account, $days );
		}

		self::render_privacy();
		WPIG_Admin_UI::close();
	}

	/**
	 * Sub-abas Portal | Instagram | Unificado (links GET que mantêm conta e período).
	 *
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 * @param string $tab     Aba atual.
	 */
	private static function render_tabs( $account, $days, $tab ) {
		echo '<nav class="wpig-subtabs" aria-label="' . esc_attr__( 'Tipo de métrica', 'wp-instagram-feed' ) . '">';
		foreach ( self::tabs() as $slug => $def ) {
			$current = $slug === $tab;
			printf(
				'<a class="wpig-subtab%1$s" href="%2$s"%3$s><span class="wpig-subtab__label">%4$s</span><span class="wpig-subtab__desc">%5$s</span></a>',
				$current ? ' is-current' : '',
				esc_url( self::url( $account, $days, $slug ) ),
				$current ? ' aria-current="page"' : '',
				esc_html( $def[0] ),
				esc_html( $def[1] )
			);
		}
		echo '</nav>';
	}

	/**
	 * Conta, período, exportação e (aba Instagram) atualização manual.
	 *
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 * @param string $tab     Aba.
	 */
	private static function render_toolbar( $account, $days, $tab ) {
		echo '<div class="wpig-toolbar wpig-metrics-toolbar">';
		WPIG_Admin_UI::account_switcher(
			WPIG_Admin::PAGE_METRICS,
			$account,
			array(
				'periodo' => $days,
				'aba'     => $tab,
			)
		);
		echo '<div class="wpig-pills" role="group" aria-label="' . esc_attr__( 'Período', 'wp-instagram-feed' ) . '">';
		foreach ( self::PERIODS as $p ) {
			printf(
				'<a class="wpig-pill%1$s" href="%2$s"%3$s>%4$s</a>',
				$p === $days ? ' is-current' : '',
				esc_url( self::url( $account, $p, $tab ) ),
				$p === $days ? ' aria-current="true"' : '',
				/* translators: %d: dias */
				esc_html( sprintf( __( 'Últimos %d dias', 'wp-instagram-feed' ), $p ) )
			);
		}
		echo '</div>';

		$exports = array(
			'portal'    => array(
				'diario'      => __( 'Impressões e cliques por dia', 'wp-instagram-feed' ),
				'publicacoes' => __( 'Publicações mais ampliadas', 'wp-instagram-feed' ),
			),
			'instagram' => array(
				'ig_diario'      => __( 'Totais por dia', 'wp-instagram-feed' ),
				'ig_publicacoes' => __( 'Publicações', 'wp-instagram-feed' ),
				'ig_stories'     => __( 'Stories', 'wp-instagram-feed' ),
			),
			'unificado' => array(
				'uni_diario'      => __( 'Portal × Instagram por dia', 'wp-instagram-feed' ),
				'uni_publicacoes' => __( 'Portal × Instagram por publicação', 'wp-instagram-feed' ),
			),
		);
		$notes   = array(
			'portal'    => __( 'Planilha (Excel) com impressões e cliques no portal no período. Não contém dados pessoais.', 'wp-instagram-feed' ),
			'instagram' => __( 'Planilha (Excel) com os números agregados da Meta. Não contém dados pessoais.', 'wp-instagram-feed' ),
			'unificado' => __( 'Planilha (Excel) com portal e Instagram lado a lado. Não contém dados pessoais.', 'wp-instagram-feed' ),
		);

		echo '<div class="wpig-metrics-toolbar__actions">';
		if ( 'instagram' === $tab ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpig-inline-form">';
			echo '<input type="hidden" name="action" value="wpig_insights_refresh">';
			wp_nonce_field( 'wpig_insights_refresh' );
			echo '<input type="hidden" name="conta" value="' . esc_attr( $account ) . '"><input type="hidden" name="periodo" value="' . esc_attr( (string) $days ) . '">';
			echo '<button type="submit" class="wpig-btn">' . WPIG_Admin_UI::icon( 'refresh', 14 ) . ' ' . esc_html__( 'Atualizar dados do Instagram', 'wp-instagram-feed' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</form>';
		}
		echo '<details class="wpig-more wpig-export">';
		echo '<summary class="wpig-btn wpig-btn--primary">' . esc_html__( 'Exportar CSV', 'wp-instagram-feed' ) . '</summary>';
		echo '<div class="wpig-more__panel">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpig-export__form">';
		echo '<input type="hidden" name="action" value="wpig_metrics_export">';
		wp_nonce_field( 'wpig_metrics_export' );
		echo '<input type="hidden" name="conta" value="' . esc_attr( $account ) . '"><input type="hidden" name="periodo" value="' . esc_attr( (string) $days ) . '">';
		echo '<p class="wpig-small wpig-muted">' . esc_html( $notes[ $tab ] ) . '</p>';
		foreach ( $exports[ $tab ] as $type => $label ) {
			echo '<button type="submit" name="tipo" value="' . esc_attr( $type ) . '" class="wpig-btn wpig-btn--sm">' . esc_html( $label ) . '</button> ';
		}
		echo '</form></div></details>';
		echo '</div></div>';
	}

	/**
	 * Gráfico de linha (SVG desenhado pelo admin.js) com botões de série.
	 *
	 * @param string $title  Título do cartão.
	 * @param array  $labels Datas.
	 * @param array  $series chave => ['label','help','lines'=>[['label','data']]].
	 * @param string $desc   Descrição.
	 */
	private static function line_chart( $title, array $labels, array $series, $desc = '' ) {
		$pills = '<div class="wpig-pills" role="group" aria-label="' . esc_attr__( 'Dado exibido no gráfico', 'wp-instagram-feed' ) . '">';
		$first = true;
		foreach ( $series as $key => $def ) {
			$pills .= '<button type="button" class="wpig-pill' . ( $first ? ' is-current' : '' ) . '" data-series="' . esc_attr( $key ) . '" aria-pressed="' . ( $first ? 'true' : 'false' ) . '">' . esc_html( $def['label'] ) . '</button>';
			$first  = false;
		}
		$pills .= '</div>';

		WPIG_Admin_UI::card_open( $title, $desc, '', $pills );
		echo '<div class="wpig-chart" data-wpig-chart="' . esc_attr( wp_json_encode( array( 'labels' => array_values( $labels ), 'series' => $series ) ) ) . '">';
		echo '<p class="wpig-chart__help" data-wpig-chart-help></p>';
		echo '<div class="wpig-chart__legend" data-wpig-chart-legend></div>';
		echo '<div class="wpig-chart__canvas" data-wpig-chart-canvas><p class="wpig-muted">' . esc_html__( 'Carregando gráfico…', 'wp-instagram-feed' ) . '</p></div>';
		echo '</div>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Coluna de uma série.
	 *
	 * @param array  $series Pontos.
	 * @param string $key    Chave.
	 * @return array
	 */
	private static function column( array $series, $key ) {
		$out = array();
		foreach ( $series as $point ) {
			$out[] = isset( $point[ $key ] ) && null !== $point[ $key ] ? (int) $point[ $key ] : null;
		}
		return $out;
	}

	/**
	 * Cabeçalho ordenável.
	 *
	 * @param string $label Rótulo.
	 * @param int    $col   Coluna.
	 * @param string $type  num|text.
	 * @param string $class Classe da célula.
	 * @return string
	 */
	private static function sort_th( $label, $col, $type = 'num', $class = '' ) {
		return '<th scope="col"' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '><button type="button" class="wpig-sort" data-sort-col="' . (int) $col . '" data-sort-type="' . esc_attr( $type ) . '">' . esc_html( $label ) . '<span class="wpig-sort__icon" aria-hidden="true"></span></button></th>';
	}

	/**
	 * Célula numérica (data-value para ordenar).
	 *
	 * @param int|float|null $value Valor.
	 * @param bool           $pct   Percentual.
	 * @return string
	 */
	private static function num_td( $value, $pct = false ) {
		return '<td class="wpig-num" data-value="' . esc_attr( null === $value ? '-1' : (string) $value ) . '">' . esc_html( $pct ? self::pct( $value ) : self::num( $value ) ) . '</td>';
	}

	/**
	 * Célula de publicação (miniatura + legenda + link).
	 *
	 * @param array $post Publicação.
	 * @return string
	 */
	private static function post_td( array $post ) {
		$caption = '' !== $post['caption'] ? $post['caption'] : __( '(sem legenda)', 'wp-instagram-feed' );
		$html    = '<td data-value="' . esc_attr( $caption ) . '"><div class="wpig-postcell">';
		$html   .= '' !== $post['thumb'] ? '<img src="' . esc_url( $post['thumb'] ) . '" alt="" width="48" height="48" loading="lazy">' : '<span class="wpig-postcell__ph" aria-hidden="true"></span>';
		$html   .= '<span class="wpig-postcell__text">';
		if ( '' !== $post['permalink'] ) {
			$html .= '<a href="' . esc_url( $post['permalink'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $caption ) . '<span class="screen-reader-text"> ' . esc_html__( '(abre o Instagram em nova aba)', 'wp-instagram-feed' ) . '</span></a>';
		} else {
			$html .= esc_html( $caption );
		}
		return $html . '</span></div></td>';
	}

	/**
	 * Tipo de mídia em português.
	 *
	 * @param string $type Tipo da API.
	 * @return string
	 */
	private static function type_label( $type ) {
		$labels = array(
			'IMAGE'          => __( 'Imagem', 'wp-instagram-feed' ),
			'VIDEO'          => __( 'Vídeo', 'wp-instagram-feed' ),
			'CAROUSEL_ALBUM' => __( 'Carrossel', 'wp-instagram-feed' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : (string) $type;
	}

	/* ------------------------------------------------------------------ */
	/* Aba Portal                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 */
	private static function render_portal( $account, $days ) {
		$site = WPIG_Analytics::site_stats( $account, $days );

		/* translators: 1: data inicial, 2: data final */
		$period = sprintf( __( 'Período: %1$s a %2$s.', 'wp-instagram-feed' ), self::date_label( $site['from'] ), self::date_label( $site['to'] ) );
		echo '<p class="wpig-metrics-status"><strong>' . esc_html__( 'Contamos apenas impressões e cliques feitos neste site, de forma anônima. Não registramos quem viu ou clicou.', 'wp-instagram-feed' ) . '</strong><br><span class="wpig-muted">' . esc_html( $period . ' ' . __( 'Impressão = o feed apareceu na tela de alguém ao rolar a página (contada uma vez por carregamento). As comparações (▲▼) são com os mesmos dias imediatamente anteriores.', 'wp-instagram-feed' ) ) . '</span></p>';

		if ( empty( $site['enabled'] ) ) {
			WPIG_Admin_UI::alert( 'warning', esc_html__( 'A contagem do portal está desligada (Configurações → Estatísticas do site). Os números abaixo são de quando ela estava ligada.', 'wp-instagram-feed' ) );
		}

		echo '<div class="wpig-kpis wpig-kpis--metrics">';
		self::kpi( __( 'Impressões', 'wp-instagram-feed' ), number_format_i18n( (int) $site['totals']['impression'] ), self::delta( $site['delta']['impression'] ), __( 'Vezes em que o feed apareceu na tela ao rolar a página.', 'wp-instagram-feed' ), 'wpig-kpi--accent' );
		foreach ( self::events() as $key => $def ) {
			self::kpi( $def[0], number_format_i18n( (int) $site['totals'][ $key ] ), self::delta( $site['delta'][ $key ] ), $def[1] );
		}
		$ctr_extra = null === $site['prev_ctr'] ? self::delta( null ) : '<span class="wpig-delta">' . esc_html(
			/* translators: %s: percentual do período anterior */
			sprintf( __( 'antes: %s', 'wp-instagram-feed' ), self::pct( $site['prev_ctr'] ) )
		) . '</span>';
		self::kpi( __( 'Cliques ÷ impressões', 'wp-instagram-feed' ), self::pct( $site['ctr'] ), $ctr_extra, __( 'Todos os cliques no feed divididos pelas impressões.', 'wp-instagram-feed' ) );
		echo '</div>';

		$labels  = self::column_dates( $site['series'] );
		$clicks  = self::column( $site['series'], 'clicks' );
		$imp     = self::column( $site['series'], 'impression' );
		$all     = array();
		$series  = array(
			'overview'   => array(
				'label' => __( 'Impressões e cliques', 'wp-instagram-feed' ),
				'help'  => __( 'Impressões do feed e total de cliques em cada dia.', 'wp-instagram-feed' ),
				'lines' => array(
					array(
						'label' => __( 'Impressões', 'wp-instagram-feed' ),
						'data'  => $imp,
					),
					array(
						'label' => __( 'Cliques', 'wp-instagram-feed' ),
						'data'  => $clicks,
					),
				),
			),
			'impression' => array(
				'label' => __( 'Impressões', 'wp-instagram-feed' ),
				'help'  => __( 'Vezes em que o feed apareceu na tela ao rolar a página.', 'wp-instagram-feed' ),
				'lines' => array(
					array(
						'label' => __( 'Impressões', 'wp-instagram-feed' ),
						'data'  => $imp,
					),
				),
			),
		);
		foreach ( self::events() as $key => $def ) {
			$line           = array(
				'label' => $def[0],
				'data'  => self::column( $site['series'], $key ),
			);
			$all[]          = $line;
			$series[ $key ] = array(
				'label' => $def[0],
				'help'  => $def[1],
				'lines' => array( $line ),
			);
		}
		$series['clicks'] = array(
			'label' => __( 'Todos os cliques', 'wp-instagram-feed' ),
			'help'  => __( 'Cliques feitos no site em cada dia, por tipo.', 'wp-instagram-feed' ),
			'lines' => $all,
		);
		self::line_chart( __( 'Impressões e cliques por dia', 'wp-instagram-feed' ), $labels, $series );

		WPIG_Admin_UI::card_open( __( 'Publicações mais ampliadas', 'wp-instagram-feed' ), __( 'Publicações que as pessoas mais clicaram para ver com mais detalhes no site, no período.', 'wp-instagram-feed' ), 'wpig-site' );
		$top = isset( $site['top_posts'] ) ? (array) $site['top_posts'] : array();
		if ( empty( $top ) ) {
			echo '<p class="wpig-empty">' . esc_html__( 'Nenhuma publicação foi ampliada no site neste período.', 'wp-instagram-feed' ) . '</p>';
		} else {
			echo '<ul class="wpig-minilist">';
			foreach ( $top as $post ) {
				echo '<li>';
				if ( ! empty( $post['thumb'] ) ) {
					echo '<img src="' . esc_url( $post['thumb'] ) . '" alt="" width="40" height="40" loading="lazy">';
				}
				echo '<span class="wpig-minilist__text">' . esc_html( ! empty( $post['caption'] ) ? $post['caption'] : __( '(sem legenda)', 'wp-instagram-feed' ) ) . '</span>';
				/* translators: %s: número de cliques */
				echo '<strong>' . esc_html( sprintf( _n( '%s clique', '%s cliques', (int) $post['opens'], 'wp-instagram-feed' ), number_format_i18n( (int) $post['opens'] ) ) ) . '</strong>';
				echo '</li>';
			}
			echo '</ul>';
		}
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Datas de uma série.
	 *
	 * @param array $series Pontos.
	 * @return string[]
	 */
	private static function column_dates( array $series ) {
		$out = array();
		foreach ( $series as $point ) {
			$out[] = (string) $point['date'];
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Aba Instagram                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Situação da coleta (dados até, pausa, indisponível, nunca coletado).
	 *
	 * @param array $ig Estatísticas do Instagram.
	 */
	private static function render_ig_status( array $ig ) {
		$fmt   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$parts = array();
		if ( '' !== $ig['data_until'] ) {
			/* translators: %s: data */
			$parts[] = sprintf( __( 'Dados da Meta até %s.', 'wp-instagram-feed' ), self::date_label( $ig['data_until'] ) );
		}
		if ( $ig['fetched_at'] ) {
			/* translators: %s: data e hora */
			$parts[] = sprintf( __( 'Última coleta: %s.', 'wp-instagram-feed' ), wp_date( $fmt, $ig['fetched_at'] ) );
		}
		/* translators: 1: data inicial, 2: data final */
		$parts[] = sprintf( __( 'Período: %1$s a %2$s.', 'wp-instagram-feed' ), self::date_label( $ig['from'] ), self::date_label( $ig['to'] ) );
		$parts[] = __( 'A Meta pode levar até 48h para consolidar os números; os últimos dias ainda podem mudar.', 'wp-instagram-feed' );

		echo '<p class="wpig-metrics-status"><strong>' . esc_html__( 'Números agregados fornecidos pela Meta (Instagram Insights): incluem quem viu pelo app ou pelo site do Instagram, não só pelo site.', 'wp-instagram-feed' ) . '</strong><br><span class="wpig-muted">' . esc_html( implode( ' ', $parts ) ) . '</span></p>';

		if ( $ig['backoff_until'] ) {
			$msg = '' !== $ig['message'] ? $ig['message'] : sprintf(
				/* translators: %s: data e hora */
				__( 'A Meta limitou temporariamente as consultas. A coleta volta a partir de %s.', 'wp-instagram-feed' ),
				wp_date( $fmt, $ig['backoff_until'] )
			);
			WPIG_Admin_UI::alert( 'warning', '<strong>' . esc_html__( 'Coleta pausada.', 'wp-instagram-feed' ) . '</strong> ' . esc_html( $msg ) . ' ' . esc_html__( 'Os números abaixo são os últimos coletados.', 'wp-instagram-feed' ) );
		} elseif ( 'unavailable' === $ig['status'] ) {
			WPIG_Admin_UI::alert( 'warning', '<strong>' . esc_html__( 'Métricas do Instagram indisponíveis.', 'wp-instagram-feed' ) . '</strong> ' . esc_html( $ig['message'] ) );
		} elseif ( 'error' === $ig['status'] ) {
			WPIG_Admin_UI::alert( 'error', '<strong>' . esc_html__( 'A última coleta falhou.', 'wp-instagram-feed' ) . '</strong> ' . esc_html( $ig['message'] ) . ' ' . esc_html__( 'O plugin tenta de novo na próxima sincronização.', 'wp-instagram-feed' ) );
		} elseif ( ! $ig['fetched_at'] && ! $ig['attempt_at'] ) {
			WPIG_Admin_UI::alert( 'info', esc_html__( 'As métricas do Instagram ainda não foram coletadas. A coleta é feita uma vez por dia, junto com a sincronização das publicações; para buscar agora, use “Atualizar dados do Instagram”.', 'wp-instagram-feed' ) );
		} elseif ( ! $ig['complete'] ) {
			WPIG_Admin_UI::alert( 'info', esc_html__( 'O histórico do Instagram ainda está sendo preenchido (até 90 dias, aos poucos). O restante será buscado nas próximas sincronizações.', 'wp-instagram-feed' ) );
		}
	}

	/**
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 */
	private static function render_instagram( $account, $days ) {
		$ig = WPIG_Analytics::instagram_stats( $account, $days );
		self::render_ig_status( $ig );

		$t = $ig['totals'];
		$d = $ig['delta'];
		echo '<div class="wpig-kpis wpig-kpis--metrics">';
		$fd = '';
		if ( null !== $ig['followers_delta'] ) {
			$n  = (int) $ig['followers_delta'];
			$fd = '<span class="wpig-delta' . ( $n > 0 ? ' wpig-delta--up' : ( $n < 0 ? ' wpig-delta--down' : '' ) ) . '">' . esc_html(
				/* translators: %s: variação de seguidores */
				sprintf( __( '%s no período', 'wp-instagram-feed' ), ( $n > 0 ? '+' : '' ) . number_format_i18n( $n ) )
			) . '</span>';
		}
		self::kpi( __( 'Seguidores', 'wp-instagram-feed' ), self::num( $ig['followers'] ), $fd, __( 'Total atual; a variação usa o histórico diário guardado pelo plugin.', 'wp-instagram-feed' ), 'wpig-kpi--accent' );
		self::kpi( __( 'Alcance', 'wp-instagram-feed' ), self::num( $t['reach'] ), self::delta( $d['reach'] ), __( 'Soma das contas alcançadas por dia (uma conta pode ser contada em mais de um dia).', 'wp-instagram-feed' ) );
		self::kpi( __( 'Visualizações', 'wp-instagram-feed' ), self::num( $t['views'] ), self::delta( $d['views'] ), __( 'Vezes em que o conteúdo foi exibido ou reproduzido (posts, reels e stories).', 'wp-instagram-feed' ) );
		self::kpi( __( 'Contas com engajamento', 'wp-instagram-feed' ), self::num( $t['accounts_engaged'] ), self::delta( $d['accounts_engaged'] ), __( 'Contas que curtiram, comentaram, salvaram, compartilharam ou responderam.', 'wp-instagram-feed' ) );
		self::kpi( __( 'Interações', 'wp-instagram-feed' ), self::num( $t['total_interactions'] ), self::delta( $d['total_interactions'] ), __( 'Curtidas, comentários, salvamentos, compartilhamentos e respostas.', 'wp-instagram-feed' ) );
		$rate_extra = null === $ig['prev_rate'] ? self::delta( null ) : '<span class="wpig-delta">' . esc_html(
			/* translators: %s: percentual do período anterior */
			sprintf( __( 'antes: %s', 'wp-instagram-feed' ), self::pct( $ig['prev_rate'] ) )
		) . '</span>';
		self::kpi( __( 'Taxa de engajamento', 'wp-instagram-feed' ), self::pct( $ig['rate'] ), $rate_extra, __( 'Interações ÷ alcance (somando os dias que têm os dois números).', 'wp-instagram-feed' ) );
		self::kpi( __( 'Cliques no link do perfil', 'wp-instagram-feed' ), self::num( $t['profile_links_taps'] ), self::delta( $d['profile_links_taps'] ), __( 'Toques nos links e botões de contato do perfil.', 'wp-instagram-feed' ) );
		if ( null !== $t['follows'] || null !== $t['unfollows'] ) {
			self::kpi( __( 'Novos seguidores / deixaram de seguir', 'wp-instagram-feed' ), self::num( $t['follows'] ) . ' / ' . self::num( $t['unfollows'] ), self::delta( $d['follows'] ), __( 'Contagem da Meta no período.', 'wp-instagram-feed' ) );
		} else {
			self::kpi( __( 'Novos seguidores / deixaram de seguir', 'wp-instagram-feed' ), '—', '', __( 'A Meta só informa para contas com 100 seguidores ou mais.', 'wp-instagram-feed' ), 'wpig-kpi--muted' );
		}
		echo '</div>';

		$s      = $ig['series'];
		$labels = self::column_dates( $s );
		self::line_chart(
			__( 'Evolução diária', 'wp-instagram-feed' ),
			$labels,
			array(
				'reach_views' => array(
					'label' => __( 'Alcance e visualizações', 'wp-instagram-feed' ),
					'help'  => __( 'Contas alcançadas e visualizações por dia (dados da Meta).', 'wp-instagram-feed' ),
					'lines' => array(
						array(
							'label' => __( 'Alcance', 'wp-instagram-feed' ),
							'data'  => self::column( $s, 'reach' ),
						),
						array(
							'label' => __( 'Visualizações', 'wp-instagram-feed' ),
							'data'  => self::column( $s, 'views' ),
						),
					),
				),
				'followers'   => array(
					'label' => __( 'Seguidores', 'wp-instagram-feed' ),
					'help'  => __( 'Total de seguidores em cada dia, guardado pelo plugin a cada sincronização.', 'wp-instagram-feed' ),
					'lines' => array(
						array(
							'label' => __( 'Seguidores', 'wp-instagram-feed' ),
							'data'  => self::column( $s, 'followers' ),
						),
					),
				),
				'engagement'  => array(
					'label' => __( 'Interações', 'wp-instagram-feed' ),
					'help'  => __( 'Interações e contas com engajamento por dia.', 'wp-instagram-feed' ),
					'lines' => array(
						array(
							'label' => __( 'Interações', 'wp-instagram-feed' ),
							'data'  => self::column( $s, 'total_interactions' ),
						),
						array(
							'label' => __( 'Contas com engajamento', 'wp-instagram-feed' ),
							'data'  => self::column( $s, 'accounts_engaged' ),
						),
					),
				),
				'profile'     => array(
					'label' => __( 'Cliques no perfil', 'wp-instagram-feed' ),
					'help'  => __( 'Toques nos links do perfil por dia.', 'wp-instagram-feed' ),
					'lines' => array(
						array(
							'label' => __( 'Cliques no link do perfil', 'wp-instagram-feed' ),
							'data'  => self::column( $s, 'profile_links_taps' ),
						),
					),
				),
			)
		);

		self::render_ig_bars( $ig );
		self::render_ig_posts( $ig );
		self::render_ig_stories( $ig );
		self::render_ig_audience( $ig );
	}

	/**
	 * Barras: interações por tipo (período atual × anterior).
	 *
	 * @param array $ig Estatísticas.
	 */
	private static function render_ig_bars( array $ig ) {
		$keys = array(
			'likes'    => __( 'Curtidas', 'wp-instagram-feed' ),
			'comments' => __( 'Comentários', 'wp-instagram-feed' ),
			'saves'    => __( 'Salvamentos', 'wp-instagram-feed' ),
			'shares'   => __( 'Compartilhamentos', 'wp-instagram-feed' ),
		);
		$cfg  = array(
			'labels'    => array_values( $keys ),
			'current'   => array(),
			'previous'  => array(),
			'curLabel'  => __( 'Período atual', 'wp-instagram-feed' ),
			'prevLabel' => __( 'Período anterior', 'wp-instagram-feed' ),
		);
		$sr   = array();
		foreach ( $keys as $key => $label ) {
			$cfg['current'][]  = $ig['totals'][ $key ];
			$cfg['previous'][] = $ig['prev'][ $key ];
			$sr[]              = $label . ': ' . self::num( $ig['totals'][ $key ] ) . ' (' . __( 'antes', 'wp-instagram-feed' ) . ': ' . self::num( $ig['prev'][ $key ] ) . ')';
		}
		WPIG_Admin_UI::card_open( __( 'Interações por tipo', 'wp-instagram-feed' ), __( 'Comparação com os mesmos dias imediatamente anteriores.', 'wp-instagram-feed' ) );
		echo '<div class="wpig-barchart" data-wpig-bars="' . esc_attr( wp_json_encode( $cfg ) ) . '">';
		echo '<div class="wpig-barchart__canvas" data-wpig-bars-canvas><p class="wpig-empty">' . esc_html__( 'Ainda não há interações registradas pela Meta neste período.', 'wp-instagram-feed' ) . '</p></div>';
		echo '<p class="screen-reader-text">' . esc_html( implode( '; ', $sr ) ) . '</p>';
		echo '</div>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Tabela de publicações com métricas da Meta (top 5 em destaque).
	 *
	 * @param array $ig Estatísticas.
	 */
	private static function render_ig_posts( array $ig ) {
		WPIG_Admin_UI::card_open( __( 'Publicações', 'wp-instagram-feed' ), __( 'Métricas da Meta desde a publicação (atualizadas diariamente nos primeiros 7 dias e semanalmente depois). Clique nos títulos das colunas para ordenar.', 'wp-instagram-feed' ), 'wpig-posts' );
		$posts = $ig['posts'];
		if ( empty( $posts ) ) {
			echo '<p class="wpig-empty">' . esc_html__( 'Nenhuma publicação em cache.', 'wp-instagram-feed' ) . '</p>';
			WPIG_Admin_UI::card_close();
			return;
		}
		usort(
			$posts,
			function ( $a, $b ) {
				$va = null === $a['interactions'] ? -1 : $a['interactions'];
				$vb = null === $b['interactions'] ? -1 : $b['interactions'];
				if ( $va === $vb ) {
					return $b['timestamp'] - $a['timestamp'];
				}
				return $vb - $va;
			}
		);
		$top = array();
		foreach ( array_slice( $posts, 0, 5 ) as $i => $post ) {
			if ( null !== $post['interactions'] && $post['interactions'] > 0 ) {
				$top[ $post['id'] ] = $i + 1;
			}
		}
		if ( $top ) {
			echo '<h3 class="wpig-demo__title">' . esc_html__( 'Top 5 por interações', 'wp-instagram-feed' ) . '</h3>';
			echo '<ol class="wpig-topstrip">';
			foreach ( $posts as $post ) {
				if ( ! isset( $top[ $post['id'] ] ) ) {
					continue;
				}
				echo '<li class="wpig-topstrip__item"><span class="wpig-topstrip__rank">' . esc_html( '#' . $top[ $post['id'] ] ) . '</span>';
				echo '' !== $post['thumb'] ? '<img src="' . esc_url( $post['thumb'] ) . '" alt="" width="48" height="48" loading="lazy">' : '<span class="wpig-topstrip__ph" aria-hidden="true"></span>';
				/* translators: %s: número de interações */
				echo '<span class="wpig-topstrip__body"><strong>' . esc_html( number_format_i18n( (int) $post['interactions'] ) ) . '</strong><small>' . esc_html__( 'interações', 'wp-instagram-feed' ) . ' · ' . esc_html( self::pct( $post['rate'] ) ) . '</small></span></li>';
			}
			echo '</ol>';
		}

		echo '<div class="wpig-tablewrap"><table class="wpig-table wpig-table--posts" data-wpig-sortable><thead><tr>';
		echo self::sort_th( __( 'Publicação', 'wp-instagram-feed' ), 0, 'text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::sort_th( __( 'Data', 'wp-instagram-feed' ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::sort_th( __( 'Tipo', 'wp-instagram-feed' ), 2, 'text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$cols = array( __( 'Alcance', 'wp-instagram-feed' ), __( 'Visualizações', 'wp-instagram-feed' ), __( 'Curtidas', 'wp-instagram-feed' ), __( 'Comentários', 'wp-instagram-feed' ), __( 'Salvos', 'wp-instagram-feed' ), __( 'Compart.', 'wp-instagram-feed' ), __( 'Interações', 'wp-instagram-feed' ), __( 'Taxa de engaj.', 'wp-instagram-feed' ) );
		foreach ( $cols as $i => $label ) {
			echo self::sort_th( $label, $i + 3, 'num', 'wpig-num' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tr></thead><tbody>';
		$fmt = get_option( 'date_format' );
		foreach ( $posts as $post ) {
			echo '<tr' . ( isset( $top[ $post['id'] ] ) ? ' class="is-top"' : '' ) . '>';
			echo self::post_td( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td data-value="' . esc_attr( (string) $post['timestamp'] ) . '">' . esc_html( $post['timestamp'] ? wp_date( $fmt, $post['timestamp'] ) : '—' ) . '</td>';
			echo '<td data-value="' . esc_attr( self::type_label( $post['type'] ) ) . '">' . esc_html( self::type_label( $post['type'] ) ) . '</td>';
			foreach ( array( 'reach', 'views', 'likes', 'comments', 'saved', 'shares', 'interactions' ) as $key ) {
				echo self::num_td( $post[ $key ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo self::num_td( $post['rate'], true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="wpig-small wpig-muted">' . esc_html__( '“—” = a Meta ainda não informou (publicação nova, métrica não disponível para o tipo ou coleta pendente).', 'wp-instagram-feed' ) . '</p>';
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Stories dos últimos dias com métricas da Meta.
	 *
	 * @param array $ig Estatísticas.
	 */
	private static function render_ig_stories( array $ig ) {
		WPIG_Admin_UI::card_open( __( 'Stories', 'wp-instagram-feed' ), __( 'As métricas de stories só ficam disponíveis na Meta por 24h, por isso o plugin guarda uma cópia por 30 dias. Valores muito baixos (menos de 5) não são informados pela Meta.', 'wp-instagram-feed' ), 'wpig-stories' );
		$stories = $ig['stories'];
		if ( ! class_exists( 'WPIG_Stories' ) ) {
			echo '<p class="wpig-empty">' . esc_html__( 'Stories não estão disponíveis nesta instalação.', 'wp-instagram-feed' ) . '</p>';
		} elseif ( empty( $stories ) ) {
			echo '<p class="wpig-empty">' . esc_html__( 'Nenhum story publicado no período (últimos 30 dias, no máximo).', 'wp-instagram-feed' ) . '</p>';
		} else {
			$fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
			echo '<div class="wpig-tablewrap"><table class="wpig-table wpig-table--stories" data-wpig-sortable><thead><tr>';
			echo self::sort_th( __( 'Story', 'wp-instagram-feed' ), 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$cols = array( __( 'Alcance', 'wp-instagram-feed' ), __( 'Visualizações', 'wp-instagram-feed' ), __( 'Respostas', 'wp-instagram-feed' ), __( 'Compart.', 'wp-instagram-feed' ), __( 'Navegação', 'wp-instagram-feed' ) );
			foreach ( $cols as $i => $label ) {
				echo self::sort_th( $label, $i + 1, 'num', 'wpig-num' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tr></thead><tbody>';
			foreach ( $stories as $story ) {
				$available = ! empty( $story['available'] );
				echo '<tr><td data-value="' . esc_attr( (string) $story['timestamp'] ) . '"><div class="wpig-postcell">';
				echo ! empty( $story['thumb_url'] ) ? '<img class="wpig-postcell__story" src="' . esc_url( $story['thumb_url'] ) . '" alt="" width="36" height="64" loading="lazy">' : '<span class="wpig-postcell__ph wpig-postcell__story" aria-hidden="true"></span>';
				echo '<span class="wpig-postcell__text">' . esc_html( wp_date( $fmt, (int) $story['timestamp'] ) );
				if ( ! $available ) {
					echo '<br><small class="wpig-muted">' . esc_html__( 'Sem métricas da Meta', 'wp-instagram-feed' ) . '</small>';
				}
				echo '</span></div></td>';
				foreach ( array( 'reach', 'views', 'replies', 'shares', 'navigation' ) as $key ) {
					echo self::num_td( $available && isset( $story[ $key ] ) ? (int) $story[ $key ] : null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
		WPIG_Admin_UI::card_close();
	}

	/**
	 * Público: demografia (100+ seguidores) e melhor horário.
	 *
	 * @param array $ig Estatísticas.
	 */
	private static function render_ig_audience( array $ig ) {
		WPIG_Admin_UI::card_open( __( 'Público', 'wp-instagram-feed' ), __( 'Dados agregados da Meta sobre seguidores e sobre quem interagiu neste mês (atualizados uma vez por semana).', 'wp-instagram-feed' ), 'wpig-audience' );
		$aud = is_array( $ig['audience'] ) ? $ig['audience'] : array();

		if ( ! empty( $aud['below'] ) || ( null !== $ig['followers'] && $ig['followers'] < WPIG_Analytics::MIN_AUDIENCE ) ) {
			echo '<div class="wpig-emptystate">' . WPIG_Admin_UI::icon( 'help', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			/* translators: %s: número de seguidores */
			echo '<p>' . esc_html( sprintf( __( 'A Meta só mostra dados de público (idade, gênero, cidades, países e horários) para contas com pelo menos 100 seguidores. Esta conta tem %s.', 'wp-instagram-feed' ), self::num( $ig['followers'] ) ) ) . '</p></div>';
			WPIG_Admin_UI::card_close();
			return;
		}
		if ( empty( $aud['fetched_at'] ) ) {
			echo '<p class="wpig-empty">' . esc_html__( 'Os dados de público ainda não foram coletados.', 'wp-instagram-feed' ) . '</p>';
			WPIG_Admin_UI::card_close();
			return;
		}

		$groups = array(
			'follower' => __( 'Seguidores', 'wp-instagram-feed' ),
			'engaged'  => __( 'Quem interagiu', 'wp-instagram-feed' ),
		);
		$titles = array(
			'age'     => __( 'Idade', 'wp-instagram-feed' ),
			'gender'  => __( 'Gênero', 'wp-instagram-feed' ),
			'city'    => __( 'Cidades', 'wp-instagram-feed' ),
			'country' => __( 'Países', 'wp-instagram-feed' ),
		);
		$genders = array(
			'F' => __( 'Feminino', 'wp-instagram-feed' ),
			'M' => __( 'Masculino', 'wp-instagram-feed' ),
			'U' => __( 'Não informado', 'wp-instagram-feed' ),
		);
		$any = false;
		foreach ( $groups as $group => $group_label ) {
			$data = isset( $aud[ $group ] ) && is_array( $aud[ $group ] ) ? $aud[ $group ] : array();
			if ( empty( $data ) ) {
				continue;
			}
			$any = true;
			echo '<h3 class="wpig-demo__title">' . esc_html( $group_label ) . '</h3><div class="wpig-demo-grid">';
			foreach ( $titles as $key => $title ) {
				if ( empty( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
					continue;
				}
				$max = max( 1, max( array_map( 'intval', $data[ $key ] ) ) );
				echo '<div><p class="wpig-demo__title">' . esc_html( $title ) . '</p><ul class="wpig-bars">';
				foreach ( $data[ $key ] as $label => $value ) {
					$label = 'gender' === $key && isset( $genders[ $label ] ) ? $genders[ $label ] : (string) $label;
					printf(
						'<li><span class="wpig-bars__label" title="%1$s">%1$s</span><span class="wpig-bars__track" aria-hidden="true"><span style="width:%2$s%%"></span></span><span class="wpig-bars__value">%3$s</span></li>',
						esc_html( $label ),
						esc_attr( (string) round( (int) $value / $max * 100, 1 ) ),
						esc_html( number_format_i18n( (int) $value ) )
					);
				}
				echo '</ul></div>';
			}
			echo '</div>';
		}

		$online = isset( $aud['online'] ) && is_array( $aud['online'] ) ? $aud['online'] : array();
		if ( count( $online ) === 24 && array_sum( $online ) > 0 ) {
			$any  = true;
			$max  = max( 1, max( $online ) );
			$best = array_search( max( $online ), $online, true );
			/* translators: %d: hora */
			echo '<h3 class="wpig-demo__title">' . esc_html( sprintf( __( 'Melhor horário: por volta das %dh (horário do Pacífico, usado pela Meta)', 'wp-instagram-feed' ), (int) $best ) ) . '</h3>';
			echo '<div class="wpig-hours" role="img" aria-label="' . esc_attr__( 'Seguidores online por hora', 'wp-instagram-feed' ) . '">';
			foreach ( $online as $hour => $value ) {
				printf(
					'<span class="wpig-hours__col%1$s" title="%2$s"><span class="wpig-hours__bar" style="height:%3$s%%"></span>%4$s</span>',
					$hour === $best ? ' is-best' : '',
					esc_attr( $hour . 'h: ' . number_format_i18n( (int) $value ) ),
					esc_attr( (string) round( (int) $value / $max * 100, 1 ) ),
					0 === $hour % 3 ? '<span class="wpig-hours__label">' . esc_html( $hour . 'h' ) . '</span>' : ''
				);
			}
			echo '</div>';
		}

		if ( ! $any ) {
			echo '<p class="wpig-empty">' . esc_html__( 'A Meta ainda não informou dados de público para esta conta.', 'wp-instagram-feed' ) . '</p>';
		}
		WPIG_Admin_UI::card_close();
	}

	/* ------------------------------------------------------------------ */
	/* Aba Unificado                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Cartão "portal × Instagram".
	 *
	 * @param string     $title    Título.
	 * @param string     $p_label  Rótulo do portal.
	 * @param int|null   $p_value  Valor do portal.
	 * @param string     $i_label  Rótulo do Instagram.
	 * @param int|null   $i_value  Valor do Instagram.
	 * @param string     $s_label  Rótulo da participação.
	 * @param float|null $share    Participação %.
	 * @param string     $help     Explicação.
	 */
	private static function vs_card( $title, $p_label, $p_value, $i_label, $i_value, $s_label, $share, $help ) {
		echo '<div class="wpig-kpi wpig-vs">';
		echo '<p class="wpig-kpi__label">' . esc_html( $title ) . '</p>';
		echo '<dl class="wpig-vs__rows">';
		echo '<div class="wpig-vs__row wpig-vs__row--portal"><dt>' . esc_html( $p_label ) . '</dt><dd>' . esc_html( self::num( $p_value ) ) . '</dd></div>';
		echo '<div class="wpig-vs__row wpig-vs__row--ig"><dt>' . esc_html( $i_label ) . '</dt><dd>' . esc_html( self::num( $i_value ) ) . '</dd></div>';
		echo '</dl>';
		$width = null === $share ? 0 : max( 0, min( 100, (float) $share ) );
		echo '<p class="wpig-vs__share"><span>' . esc_html( $s_label ) . '</span> <strong>' . esc_html( self::pct( $share ) ) . '</strong></p>';
		echo '<span class="wpig-vs__meter" aria-hidden="true"><span style="width:' . esc_attr( (string) $width ) . '%"></span></span>';
		echo '<p class="wpig-kpi__note">' . esc_html( $help ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param string $account Conta.
	 * @param int    $days    Período.
	 */
	private static function render_unified( $account, $days ) {
		$uni = WPIG_Analytics::unified_stats( $account, $days );
		$ig  = $uni['ig'];

		/* translators: 1: data inicial, 2: data final */
		$period = sprintf( __( 'Período: %1$s a %2$s.', 'wp-instagram-feed' ), self::date_label( $uni['from'] ), self::date_label( $uni['to'] ) );
		echo '<p class="wpig-metrics-status"><strong>' . esc_html__( 'Visão combinada: Site = contagem anônima e própria do plugin neste site; Instagram = dados agregados da Meta (todas as origens, inclusive o app).', 'wp-instagram-feed' ) . '</strong><br><span class="wpig-muted">' . esc_html( $period . ' ' . __( 'As duas fontes medem coisas diferentes e não devem ser somadas; os percentuais mostram o peso do portal em relação ao Instagram. Os dados da Meta dos últimos 2 dias podem estar incompletos (atraso de até 48h).', 'wp-instagram-feed' ) ) . '</span>';
		if ( '' !== $ig['data_until'] ) {
			/* translators: %s: data */
			echo '<br><span class="wpig-muted">' . esc_html( sprintf( __( 'Dados da Meta até %s.', 'wp-instagram-feed' ), self::date_label( $ig['data_until'] ) ) ) . '</span>';
		}
		echo '</p>';

		if ( ! $ig['has_data'] ) {
			$msg = 'unavailable' === $ig['status'] && '' !== $ig['message'] ? $ig['message'] : __( 'Ainda não há dados do Instagram para comparar. Veja a aba Instagram.', 'wp-instagram-feed' );
			WPIG_Admin_UI::alert( 'info', esc_html( $msg ) );
		}

		echo '<div class="wpig-kpis wpig-kpis--metrics wpig-kpis--vs">';
		self::vs_card(
			__( 'Exposição', 'wp-instagram-feed' ),
			__( 'Impressões no portal', 'wp-instagram-feed' ),
			$uni['impressions'],
			__( 'Visualizações no Instagram', 'wp-instagram-feed' ),
			$uni['views'],
			__( 'Participação do portal:', 'wp-instagram-feed' ),
			$uni['share_exposure'],
			__( 'Impressões ÷ (impressões + visualizações).', 'wp-instagram-feed' )
		);
		self::vs_card(
			__( 'Engajamento', 'wp-instagram-feed' ),
			__( 'Cliques no portal', 'wp-instagram-feed' ),
			$uni['clicks'],
			__( 'Interações no Instagram', 'wp-instagram-feed' ),
			$uni['interactions'],
			__( 'Participação do portal:', 'wp-instagram-feed' ),
			$uni['share_engagement'],
			__( 'Cliques ÷ (cliques + interações).', 'wp-instagram-feed' )
		);
		self::vs_card(
			__( 'Publicações vistas', 'wp-instagram-feed' ),
			__( 'Ampliadas no portal', 'wp-instagram-feed' ),
			$uni['opens'],
			__( 'Visualizações no Instagram', 'wp-instagram-feed' ),
			$uni['views'],
			__( 'Ampliadas ÷ visualizações:', 'wp-instagram-feed' ),
			$uni['opens_vs_views'],
			__( 'Quanto o portal representa das visualizações totais da Meta.', 'wp-instagram-feed' )
		);
		self::vs_card(
			__( 'Seguidores', 'wp-instagram-feed' ),
			__( 'Cliques em Seguir pelo portal', 'wp-instagram-feed' ),
			$uni['follow'],
			'follows' === $uni['new_followers_source'] ? __( 'Novos seguidores (Meta)', 'wp-instagram-feed' ) : __( 'Ganho de seguidores', 'wp-instagram-feed' ),
			$uni['new_followers'],
			__( 'Cliques ÷ novos seguidores:', 'wp-instagram-feed' ),
			$uni['follow_vs_new'],
			__( 'Estimativa: nem todo clique em Seguir vira um seguidor, e a Meta só informa novos seguidores para contas com 100+ seguidores (senão usamos o ganho líquido).', 'wp-instagram-feed' )
		);
		echo '</div>';

		$s      = $uni['series'];
		$labels = self::column_dates( $s );
		$lines  = array(
			'impressions'  => array(
				'label' => __( 'Impressões no portal', 'wp-instagram-feed' ),
				'data'  => self::column( $s, 'impressions' ),
			),
			'views'        => array(
				'label' => __( 'Visualizações no Instagram', 'wp-instagram-feed' ),
				'data'  => self::column( $s, 'views' ),
			),
			'clicks'       => array(
				'label' => __( 'Cliques no portal', 'wp-instagram-feed' ),
				'data'  => self::column( $s, 'clicks' ),
			),
			'interactions' => array(
				'label' => __( 'Interações no Instagram', 'wp-instagram-feed' ),
				'data'  => self::column( $s, 'interactions' ),
			),
		);
		self::line_chart(
			__( 'Portal × Instagram por dia', 'wp-instagram-feed' ),
			$labels,
			array(
				'exposure'   => array(
					'label' => __( 'Exposição', 'wp-instagram-feed' ),
					'help'  => __( 'Impressões do feed no portal × visualizações no Instagram.', 'wp-instagram-feed' ),
					'lines' => array( $lines['impressions'], $lines['views'] ),
				),
				'engagement' => array(
					'label' => __( 'Engajamento', 'wp-instagram-feed' ),
					'help'  => __( 'Cliques no portal × interações no Instagram.', 'wp-instagram-feed' ),
					'lines' => array( $lines['clicks'], $lines['interactions'] ),
				),
				'all'        => array(
					'label' => __( 'Todos', 'wp-instagram-feed' ),
					'help'  => __( 'As quatro séries juntas. Dias sem dado da Meta aparecem como falha na linha.', 'wp-instagram-feed' ),
					'lines' => array_values( $lines ),
				),
			)
		);

		WPIG_Admin_UI::card_open( __( 'Por publicação', 'wp-instagram-feed' ), __( 'Métricas da Meta (desde a publicação) junto com as aberturas e cliques no portal no período. Clique nos títulos das colunas para ordenar.', 'wp-instagram-feed' ), 'wpig-unified-posts' );
		$posts = $uni['posts'];
		if ( empty( $posts ) ) {
			echo '<p class="wpig-empty">' . esc_html__( 'Nenhuma publicação em cache.', 'wp-instagram-feed' ) . '</p>';
		} else {
			usort(
				$posts,
				function ( $a, $b ) {
					return $b['timestamp'] - $a['timestamp'];
				}
			);
			echo '<div class="wpig-tablewrap"><table class="wpig-table wpig-table--posts" data-wpig-sortable><thead><tr>';
			echo self::sort_th( __( 'Publicação', 'wp-instagram-feed' ), 0, 'text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo self::sort_th( __( 'Data', 'wp-instagram-feed' ), 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$cols = array(
				__( 'Visualizações (Instagram)', 'wp-instagram-feed' ),
				__( 'Alcance (Instagram)', 'wp-instagram-feed' ),
				__( 'Interações (Instagram)', 'wp-instagram-feed' ),
				__( 'Ampliações (portal)', 'wp-instagram-feed' ),
				__( 'Ver no Instagram (portal)', 'wp-instagram-feed' ),
				__( 'Ampliações ÷ visualizações', 'wp-instagram-feed' ),
			);
			foreach ( $cols as $i => $label ) {
				echo self::sort_th( $label, $i + 2, 'num', 'wpig-num' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tr></thead><tbody>';
			$fmt = get_option( 'date_format' );
			foreach ( $posts as $post ) {
				echo '<tr>';
				echo self::post_td( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td data-value="' . esc_attr( (string) $post['timestamp'] ) . '">' . esc_html( $post['timestamp'] ? wp_date( $fmt, $post['timestamp'] ) : '—' ) . '</td>';
				echo self::num_td( $post['views'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::num_td( $post['reach'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::num_td( $post['interactions'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::num_td( $post['opens'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::num_td( $post['ig_clicks'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::num_td( $post['share'], true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
		WPIG_Admin_UI::card_close();
	}

	/* ------------------------------------------------------------------ */
	/* LGPD                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Nota de privacidade (todas as abas).
	 */
	private static function render_privacy() {
		echo '<div class="wpig-privacy">';
		echo '<p class="wpig-privacy__title">' . WPIG_Admin_UI::icon( 'shield', 16 ) . esc_html__( 'Privacidade (LGPD)', 'wp-instagram-feed' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p>' . esc_html__( 'Não é possível saber quem visualizou ou clicou em uma publicação ou story — nem pelo portal, nem pela Meta.', 'wp-instagram-feed' ) . '</p>';
		echo '<p>' . esc_html__( 'Portal: apenas contadores anônimos somados por dia (impressões e cliques). Não guardamos IP, cookies, nome de usuário nem navegador.', 'wp-instagram-feed' ) . '</p>';
		echo '<p>' . esc_html__( 'Instagram: números agregados fornecidos pela Meta (Insights). Nada que identifique pessoas é recebido ou armazenado; os dados de público só existem como totais por faixa (idade, gênero, cidade, país).', 'wp-instagram-feed' ) . '</p>';
		echo '<p>' . esc_html__( 'As exportações CSV contêm somente esses números agregados.', 'wp-instagram-feed' ) . '</p>';
		echo '</div>';
	}
}
