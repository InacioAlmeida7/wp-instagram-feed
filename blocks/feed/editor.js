/*!
 * WP Instagram Feed — bloco do editor (sem build).
 * Usa os globais wp.blocks, wp.element, wp.components, wp.blockEditor,
 * wp.serverSideRender e wp.i18n.
 */
(function (wp) {
	'use strict';

	if (!wp || !wp.blocks || !wp.element) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var components = wp.components;
	var PanelBody = components.PanelBody;
	var RangeControl = components.RangeControl;
	var SelectControl = components.SelectControl;
	var ToggleControl = components.ToggleControl;
	var Disabled = components.Disabled;
	var blockEditor = wp.blockEditor || wp.editor;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var ServerSideRender = wp.serverSideRender;
	var TD = 'wp-instagram-feed';

	function toggle(props, name, label) {
		return el(ToggleControl, {
			label: label,
			checked: !!props.attributes[name],
			__nextHasNoMarginBottom: true,
			onChange: function (value) {
				var patch = {};
				patch[name] = !!value;
				props.setAttributes(patch);
			}
		});
	}

	function accountControl(props) {
		var accounts = (window.wpigBlock && Array.isArray(window.wpigBlock.accounts)) ? window.wpigBlock.accounts : [];
		if (accounts.length < 2 && !props.attributes.conta) {
			return null;
		}
		var options = [{ label: __('Conta padrão', TD), value: '' }].concat(accounts.map(function (a) {
			return { label: String(a.label), value: String(a.value) };
		}));
		return el(SelectControl, {
			label: __('Conta do Instagram', TD),
			value: props.attributes.conta || '',
			options: options,
			help: __('Use “Conta padrão” na maioria dos casos.', TD),
			__nextHasNoMarginBottom: true,
			onChange: function (value) {
				props.setAttributes({ conta: value || '' });
			}
		});
	}

	function Edit(props) {
		var attrs = props.attributes;
		var blockProps = useBlockProps ? useBlockProps() : {};

		var inspector = el(
			InspectorControls,
			null,
			el(
				PanelBody,
				{ title: __('Conteúdo', TD), initialOpen: true },
				accountControl(props),
				el(RangeControl, {
					label: __('Quantidade de publicações', TD),
					value: attrs.posts,
					min: 1,
					max: 50,
					__nextHasNoMarginBottom: true,
					onChange: function (value) {
						props.setAttributes({ posts: parseInt(value, 10) || 9 });
					}
				}),
				el(RangeControl, {
					label: __('Colunas', TD),
					value: attrs.colunas,
					min: 1,
					max: 6,
					__nextHasNoMarginBottom: true,
					onChange: function (value) {
						props.setAttributes({ colunas: parseInt(value, 10) || 3 });
					}
				}),
				el(SelectControl, {
					label: __('Layout', TD),
					value: attrs.layout,
					options: [
						{ label: __('Grade', TD), value: 'grid' },
						{ label: __('Carrossel', TD), value: 'carrossel' }
					],
					__nextHasNoMarginBottom: true,
					onChange: function (value) {
						props.setAttributes({ layout: value });
					}
				}),
				attrs.layout === 'carrossel' ? el(RangeControl, {
					label: __('Tempo do carrossel (segundos)', TD),
					help: __('Intervalo do avanço automático. 0 = não avança sozinho.', TD),
					value: typeof attrs.tempo === 'number' ? attrs.tempo : 5,
					min: 0,
					max: 60,
					__nextHasNoMarginBottom: true,
					onChange: function (value) {
						var n = parseInt(value, 10);
						props.setAttributes({ tempo: isNaN(n) ? 5 : Math.max(0, Math.min(60, n)) });
					}
				}) : null
			),
			el(
				PanelBody,
				{ title: __('Exibição', TD), initialOpen: false },
				toggle(props, 'cabecalho', __('Mostrar cabeçalho do perfil (foto, nome e números)', TD)),
				el(ToggleControl, {
					label: __('Mostrar botão “Seguir no Instagram”', TD),
					checked: typeof attrs.seguir === 'boolean' ? attrs.seguir : attrs.cabecalho !== false,
					__nextHasNoMarginBottom: true,
					onChange: function (value) {
						props.setAttributes({ seguir: !!value });
					}
				}),
				toggle(props, 'stories', __('Mostrar stories (quando houver)', TD)),
				toggle(props, 'legenda', __('Mostrar legenda', TD)),
				toggle(props, 'curtidas', __('Mostrar curtidas', TD)),
				toggle(props, 'comentarios', __('Mostrar comentários', TD)),
				toggle(props, 'lightbox', __('Abrir publicações em lightbox', TD)),
				toggle(props, 'carregarMais', __('Botão "Carregar mais"', TD)),
				toggle(props, 'verMais', __('Link "Ver mais no Instagram"', TD))
			)
		);

		var preview = ServerSideRender
			? el(Disabled, null, el(ServerSideRender, { block: 'wpig/instagram-feed', attributes: attrs }))
			: el('p', null, __('Feed do Instagram (pré-visualização indisponível).', TD));

		return el(Fragment, null, inspector, el('div', blockProps, preview));
	}

	wp.blocks.registerBlockType('wpig/instagram-feed', {
		edit: Edit,
		save: function () {
			return null;
		}
	});
}(window.wp));
