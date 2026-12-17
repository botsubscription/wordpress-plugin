(function (blocks, blockEditor, components, element, i18n) {
	'use strict';

	var createElement = element.createElement;
	var Fragment = element.Fragment;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var PanelBody = components.PanelBody;
	var ToggleControl = components.ToggleControl;
	var SelectControl = components.SelectControl;
	var __ = i18n.__;

	blocks.registerBlockType('botsubscription/checkout', {
		edit: function (props) {
			var preview = element.useState('plans');
			var mode = preview[0];
			var title = mode === 'login' ? __('Connect your account', 'botsubscription-checkout')
				: (mode === 'pending' ? __('Your payment', 'botsubscription-checkout') : __('Checkout', 'botsubscription-checkout'));
			var blockProps = useBlockProps({
				'data-checkout-state': mode === 'login' ? 'unauthenticated' : (mode === 'plans' ? 'ready' : 'pending'),
				className: 'botsubscription-checkout' + (props.attributes.compact ? ' botsubscription-checkout--compact' : '')
			});

			return createElement(
				Fragment,
				null,
				createElement(
					InspectorControls,
					null,
					createElement(
						PanelBody,
						{ title: __('Checkout display', 'botsubscription-checkout'), initialOpen: true },
						createElement(SelectControl, {
							label: __('Preview state', 'botsubscription-checkout'),
							value: mode,
							onChange: preview[1],
							options: [
								{ value: 'plans', label: __('Plan selection', 'botsubscription-checkout') },
								{ value: 'login', label: __('Customer login', 'botsubscription-checkout') },
								{ value: 'pending', label: __('Payment pending', 'botsubscription-checkout') }
							]
						}),
						createElement(ToggleControl, {
							label: __('Show checkout title', 'botsubscription-checkout'),
							checked: props.attributes.showTitle,
							onChange: function (value) { props.setAttributes({ showTitle: value }); }
						}),
						createElement(ToggleControl, {
							label: __('Compact width', 'botsubscription-checkout'),
							checked: props.attributes.compact,
							onChange: function (value) { props.setAttributes({ compact: value }); }
						})
					)
				),
				createElement(
					'div',
					blockProps,
					createElement('div', { className: 'botsubscription-checkout__frame' },
						props.attributes.showTitle ? createElement('h2', { className: 'botsubscription-checkout__title' }, title) : null,
						createElement('p', { className: 'botsubscription-checkout__status' }, __('Design preview with sample content only. Login and payments are disabled.', 'botsubscription-checkout')),
						createElement('div', { className: 'botsubscription-checkout__content' },
							mode === 'plans' ? createElement('nav', { className: 'botsubscription-checkout__sidebar', 'aria-hidden': 'true' },
								createElement('button', { type: 'button', className: 'botsubscription-checkout__menu-toggle', 'aria-expanded': 'false', disabled: true }, __('Account menu', 'botsubscription-checkout')),
								createElement('div', { className: 'botsubscription-checkout__menu' },
									createElement('span', { className: 'botsubscription-checkout__group' }, __('My account', 'botsubscription-checkout')),
									createElement('a', { 'data-page': 'checkout', 'aria-current': 'page' }, title),
									createElement('a', { 'data-page': 'memberships' }, __('Memberships', 'botsubscription-checkout')),
									createElement('span', { className: 'botsubscription-checkout__group' }, __('Payments', 'botsubscription-checkout')),
									createElement('a', { 'data-page': 'payment-methods' }, __('Payment methods', 'botsubscription-checkout')),
									createElement('a', { 'data-page': 'payment-history' }, __('Payment history', 'botsubscription-checkout')),
									createElement('span', { className: 'botsubscription-checkout__group' }, __('Wallet', 'botsubscription-checkout')),
									createElement('a', { 'data-page': 'balance' }, __('Balance', 'botsubscription-checkout'))
								)
							) : null,
							mode === 'plans' ? createElement(
								'div', { className: 'botsubscription-checkout__form' },
								createElement('div', { className: 'botsubscription-checkout__order', 'data-layout': 'single' },
									createElement('div', { className: 'botsubscription-checkout__plans', 'data-single': 'true' },
										createElement('span', { className: 'botsubscription-checkout__eyebrow' }, __('Membership', 'botsubscription-checkout')),
										createElement('strong', { className: 'botsubscription-checkout__plan-name' }, __('Example plan', 'botsubscription-checkout')),
										createElement('span', { className: 'botsubscription-checkout__plan-meta' }, __('1 month', 'botsubscription-checkout'))),
									createElement('div', { className: 'botsubscription-checkout__summary' },
										createElement('span', { className: 'botsubscription-checkout__plan-price' }, __('$29.99', 'botsubscription-checkout')))
								),
								createElement('div', { className: 'botsubscription-checkout__payment' },
									createElement('fieldset', { className: 'botsubscription-checkout__merchants' },
										createElement('legend', null, __('Payment method', 'botsubscription-checkout')),
										createElement('label', null, __('Available payment option', 'botsubscription-checkout'),
											createElement('input', { type: 'radio', checked: true, disabled: true }))),
									createElement('button', { type: 'submit', disabled: true, className: 'botsubscription-checkout__button wp-element-button' }, __('Continue to payment', 'botsubscription-checkout'))
								)
							) : mode === 'login' ? createElement(
								'div', { className: 'botsubscription-checkout__form' },
								createElement('p', null, __('Log in with this project’s chat platform to continue.', 'botsubscription-checkout')),
								createElement('button', { type: 'button', disabled: true, className: 'botsubscription-checkout__button wp-element-button' }, __('Log in with Discord or Telegram', 'botsubscription-checkout'))
							) : createElement('div', { className: 'botsubscription-checkout__action' },
								createElement('p', { className: 'botsubscription-checkout__status' }, __('Payment is pending confirmation.', 'botsubscription-checkout')),
								createElement('button', { type: 'button', disabled: true, className: 'botsubscription-checkout__button wp-element-button' }, __('Check payment status', 'botsubscription-checkout'))
							)
						)
					)
				)
			);
		},
		save: function () {
			return null;
		}
	});
}(window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element, window.wp.i18n));
