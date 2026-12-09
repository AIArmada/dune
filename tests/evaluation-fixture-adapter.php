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
} else {
    exit(2);
}
