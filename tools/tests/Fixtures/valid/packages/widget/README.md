# psr-components/widget

Widgets that exist to exercise the validator.

## Installation

```bash
# install it
composer require psr-components/widget
```

## Quickstart

```php
$widget = new Widget(size: 2)->resize(3);

echo $widget->size, Widget::LIMIT;
```

## Usage

A widget has a size, and `$sizes[0](LICENSE-MIT)` is code. Read the source, the [licence](LICENSE-MIT), the [quickstart](#quickstart) and [the web](https://example.com).

## Testing

Use `FakeWidget` in tests.

## Errors

| Exception | Thrown when |
| --- | --- |
| `WidgetBroken` | the widget breaks |

###### Deepest

Nothing deeper.
