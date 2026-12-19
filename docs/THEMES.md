# Calculator templates

Use the `template` shortcode attribute to select a design for a calculator.
The [shortcode reference](../README.md#shortcodes) lists the built-in templates.

| Shortcode | Result |
| --- | --- |
| `[dosage_calculator]` | Uses the template chosen in Settings, initially `default`. |
| `[dosage_calculator template="dark"]` | Selects the built-in dark template. |
| `[dosage_calculator template="orchard"]` | Uses a custom template you saved with the slug `orchard` in Template Builder. |

Existing shortcodes can still contain the legacy `theme` attribute. It does
not select the visual template. To migrate `theme="dark"`, replace it with
`template="dark"`. Check the built-in list or Template Builder for the
desired slug when migrating older names.

For a site-specific CSS override, target the calculator's `data-template`
attribute. For example, this rule changes the outside margin of dark calculators.

```css
#adc-calculator[data-template="dark"] {
    margin-block: 2rem;
}
```
