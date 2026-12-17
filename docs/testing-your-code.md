# Testing your code with the fake

How to swap the manager for a fake and assert which drivers your code used.

```php
use Vimatech\Integrations\Facades\Integrations;

it('uses the SDI driver for Italian invoices', function () {
    $fake = Integrations::fake();

    app(InvoiceSender::class)->send($italianInvoice);

    $fake->assertDriverUsed('einvoice', 'sdi');
});
```

`Integrations::fake()` keeps the **real routing logic**, so context routing still picks the right key, and returns recording doubles. When you need real behaviour, pass your own fakes:

```php
$fake = Integrations::fake([
    'einvoice:sdi' => new FakeEInvoiceNetwork(),   // your double implementing the capability contract
]);
```

The fake offers `assertDriverUsed()`, `assertDriverNotUsed()`, `assertNothingUsed()` and `used()` for the raw record.
