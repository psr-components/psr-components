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

## Core concepts

A widget has a size.

## Testing

Widgets need no fakes.

## Errors

Widgets never fail.

## Next steps

Read the source.
