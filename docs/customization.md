# Checkout Customization

The checkout inherits the theme font and provides its own default palette.
Its Gutenberg block also supports WordPress-native foreground, background,
gradient, spacing, typography, border, width, and additional CSS class controls.
These controls are the normal administrator-facing customization surface.

Open **BotSubscription > Checkout** and find **Checkout design**. When the selected page
is using automatic checkout injection, choose **Add editable checkout block and
open editor**. The plugin appends one BotSubscription Checkout block without
replacing existing page content. The checkout then appears in the normal block
editor, where selecting it exposes its display settings and WordPress Styles
controls. Pages that already contain the block link directly to that editor.

Account pages created in **BotSubscription > Account pages** start
with the checkout page template and the top-level checkout block's color,
typography and alignment settings. Edit each page independently in **Pages**.
The assigned page ID determines which section the block displays.

Select **Wide width** on themes that support it for persistent sidebar
navigation. Below 52rem of block width, use **Account menu** to navigate.
Each link loads one page. Unsaved form values are local to the current
view. In-progress payments can be recovered on the checkout page.

The block's **Preview state** selector shows sample plan-selection, login, or
pending-payment content using the public checkout stylesheet. These are design
previews, not live project data: they make no API requests and cannot start a
login or payment. Preview state is not saved in the published block. Verify the
finished page in the active theme, including mobile widths and keyboard use.

A page using `[botsubscription_checkout]` continues to work, but the shortcode
does not expose visual block controls. Replace the shortcode with the block
when editor-based design is required; do not leave both on the same page.

## CSS

The default palette uses the same blues as the BotSubscription administration
screens. The public stylesheet exposes stable variables on the checkout wrapper.
The example below overrides them; the plugin's own defaults are in
`assets/css/checkout.css`. The dark feature panels (sign-in, single plan,
selected plan, memberships, balance and payment completion) keep their navy
palette when these variables change; restyle them with custom CSS if needed.

```css
.botsubscription-checkout {
	--botsubscription-checkout-accent: #1d4ed8;
	--botsubscription-checkout-action: #1d4ed8;
	--botsubscription-checkout-action-text: #ffffff;
	--botsubscription-checkout-surface: #ffffff;
	--botsubscription-checkout-text: #172033;
	--botsubscription-checkout-border: #d8deea;
	--botsubscription-checkout-radius: 1rem;
	--botsubscription-checkout-space: 2rem;
	--botsubscription-checkout-shadow: 0 1rem 3rem rgba(23, 32, 51, 0.12);
}
```

Place custom rules in a child theme, the Site Editor's supported additional-CSS
surface, or a dedicated site plugin. The main semantic selectors are:

- `.botsubscription-checkout`
- `.botsubscription-checkout__title`
- `.botsubscription-checkout__sidebar`
- `.botsubscription-checkout__menu`
- `.botsubscription-checkout__payment-methods`
- `.botsubscription-checkout__status`
- `.botsubscription-checkout__plans`
- `.botsubscription-checkout__plan`
- `.botsubscription-checkout__fields`
- `.botsubscription-checkout__field`
- `.botsubscription-checkout__button`
- `.botsubscription-checkout__action`

Checkout buttons also use WordPress's `wp-element-button` class so theme button
styles apply without provider-specific overrides.

### Payment provider logos

The plugin does not ship third-party logos. Payment choices show the first
letter of the provider label. Elements that represent a
provider carry a `data-provider` attribute such as `paypal`, `paystack`,
`stripe` or `fastspring`. To show official artwork, download it from the
provider's brand resources, follow their usage guidelines, host the file with
your theme and set `--bs-logo`:

```css
.botsubscription-checkout [data-provider="paypal"] {
	--bs-logo: url("/wp-content/themes/example-child/images/paypal.svg");
}
.botsubscription-checkout__merchants label[data-provider="paypal"]::before {
	content: "";
	background: var(--bs-logo) center / contain no-repeat;
}
```

The first rule covers saved payment methods and the payment summary. The second
replaces the initial on the payment option itself. For the selected state,
apply the same background to the label's `:has(input:checked)::before` rule.

## Template override

For changes to the outer checkout region, copy the plugin's `templates/checkout.php` to the
active child theme as:

```text
botsubscription-checkout/checkout.php
```

The override receives `$instance_id`, `$configured`, `$attributes`,
`$botsubscription_checkout_classes`, and `$wrapper_attributes`. It must retain:

- one wrapper carrying `data-botsubscription-checkout` and `data-configured`;
- a unique wrapper ID;
- one `[data-checkout-status]` live status region;
- one `[data-checkout-content]` mount;
- an accessible name for the checkout region.

The `botsubscription_checkout_template_path` filter can select another trusted
PHP template. The `botsubscription_checkout_before` and
`botsubscription_checkout_after` actions receive the public presentation
attributes and instance ID and may render surrounding site-owned content.
None of these values contains the project API key or webhook secret.

The template does not define the inner plan cards, form fields, or payment
actions. Those are rendered and replaced by the checkout JavaScript. Use the
documented classes and CSS variables to style them; moving or replacing their
DOM nodes is not a supported extension point. Fully custom inner-form templates
are not currently supported.

## JavaScript

The settings screen does not store or execute arbitrary JavaScript or HTML.
Executable customization belongs in a reviewed child theme or site plugin and
should be enqueued with WordPress APIs. This keeps code versionable and avoids
turning a settings value into a persistent cross-site-scripting boundary.

Custom code must not replace checkout requests, infer payment completion from
a provider redirect, collect raw payment credentials, or read and transmit
customer inputs. The plugin's state machine, same-origin REST boundary, and
authoritative completion checks remain responsible for transaction behavior.
