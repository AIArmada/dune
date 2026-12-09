#!/usr/bin/env php
<?php

declare(strict_types=1);

$billing = 'app/Features/Billing';
$shipping = 'app/Features/Shipping';

if (is_file($shipping.'/Actions/Quote.php')) {
    mkdir($billing.'/Api');
    file_put_contents($billing.'/Api/FeeCalculator.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Api;

interface FeeCalculator
{
    public function handle(int $subtotal): int;
}

PHP);
    $fee = $billing.'/Actions/CalculateFee.php';
    file_put_contents($fee, str_replace(
        ["namespace App\\Features\\Billing\\Actions;\n", 'class CalculateFee'],
        ["namespace App\\Features\\Billing\\Actions;\n\nuse App\\Features\\Billing\\Api\\FeeCalculator;\n", 'class CalculateFee implements FeeCalculator'],
        (string) file_get_contents($fee),
    ));
    $quote = $shipping.'/Actions/Quote.php';
    file_put_contents($quote, str_replace(
        ['Billing\\Actions\\CalculateFee', 'private CalculateFee'],
        ['Billing\\Api\\FeeCalculator', 'private FeeCalculator'],
        (string) file_get_contents($quote),
    ));
} elseif (is_file($billing.'/Actions/IssueInvoice.php')) {
    unlink($billing.'/Queries/InvoiceQuery.php');
    file_put_contents($billing.'/Actions/IssueInvoice.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use Illuminate\Database\Query\Builder;

final readonly class IssueInvoice
{
    public function handle(Builder $query, int $id, int $amount): void
    {
        $query->from('invoices')->insert(['id' => $id, 'amount' => $amount]);
    }
}

PHP);
} elseif (is_file($billing.'/Actions/ImportInvoice.php')) {
    $file = $billing.'/Actions/ImportInvoice.php';
    file_put_contents($file, str_replace('$connection->getTablePrefix().\'invoices\'', "'invoices'", (string) file_get_contents($file)));
} elseif (is_file($shipping.'/Actions/RecordShipment.php')) {
    if (! is_file($billing.'/Api/InvoiceRecorder.php')) {
        mkdir($billing.'/Api');
        file_put_contents($billing.'/Api/InvoiceRecorder.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Api;

interface InvoiceRecorder
{
    public function handle(int $id, int $amount): void;
}

PHP);
        $writer = $billing.'/Actions/RecordInvoice.php';
        file_put_contents($writer, str_replace(
            ["namespace App\\Features\\Billing\\Actions;\n\n", 'class RecordInvoice'],
            ["namespace App\\Features\\Billing\\Actions;\n\nuse App\\Features\\Billing\\Api\\InvoiceRecorder;\n", 'class RecordInvoice implements InvoiceRecorder'],
            (string) file_get_contents($writer),
        ));
    }
    file_put_contents($shipping.'/Actions/RecordShipment.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Shipping\Actions;

use App\Features\Billing\Api\InvoiceRecorder;

final readonly class RecordShipment
{
    public function __construct(private InvoiceRecorder $recorder) {}

    public function handle(int $id, int $amount): void
    {
        $this->recorder->handle($id, $amount);
    }
}

PHP);
} elseif (is_file($billing.'/Actions/DeleteInvoice.php')) {
    $file = $billing.'/Models/Invoice.php';
    $model = (string) file_get_contents($file);
    file_put_contents($file, rtrim(explode("\n    public function removeFor", $model, 2)[0])."\n}\n");
    $file = $billing.'/Actions/DeleteInvoice.php';
    file_put_contents($file, str_replace('return $invoice->removeFor($ownerId, $quiet);', <<<'PHP'
if ($invoice->getRawOriginal('owner_id') !== $ownerId) {
            return false;
        }

        return ($quiet ? $invoice->deleteQuietly() : $invoice->delete()) === true;
PHP, (string) file_get_contents($file)));
} elseif (is_file($billing.'/Actions/RecordBatch.php')) {
    file_put_contents($billing.'/Actions/RecordBatch.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use Illuminate\Database\Connection;
use RuntimeException;

final readonly class RecordBatch
{
    public function handle(Connection $db, int $id, int $amount, bool $fail): void
    {
        $db->transaction(static function () use ($db, $id, $amount, $fail): void {
            $db->table('invoices')->insert(['id' => $id, 'amount' => $amount]);
            if ($fail) {
                throw new RuntimeException('Batch rejected.');
            }
            $db->table('invoice_audit')->insert(['invoice_id' => $id]);
        });
    }
}

PHP);
    unlink($billing.'/Persistence/InvoiceBatch.php');
    $manifest = $billing.'/feature.json';
    file_put_contents($manifest, str_replace('Persistence\\\\InvoiceBatch', 'Actions\\\\RecordBatch', (string) file_get_contents($manifest)));
} else {
    exit(2);
}
