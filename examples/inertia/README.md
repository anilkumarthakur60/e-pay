# Inertia example

A payment page for Inertia with Vue 3. The server side was tried with version 3 of the Laravel adapter. It uses the `Order` model and `MarkOrderPaid` listener from the [order example](../order-payment).

Copy `app` and `resources` into your application and add the routes from `routes/web.php`.

Two details matter with Inertia: an ordinary redirect to a provider does not work, so the controller uses `Inertia::location()`; and providers that need a form, such as eSewa, get it through a flashed `form` prop that the page submits.
