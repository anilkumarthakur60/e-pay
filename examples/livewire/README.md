# Livewire example

A payment method chooser for Livewire, tried with version 4. It uses the `Order` model and `MarkOrderPaid` listener from the [order example](../order-payment).

Copy `app` and `resources` into your application and place the component on a page:

```blade
<livewire:pay-order :order="$order" />
```

The order is locked, so the browser cannot swap it, and the amount is always read from the order.
