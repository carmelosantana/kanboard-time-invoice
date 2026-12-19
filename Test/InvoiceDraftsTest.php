<?php

require_once 'tests/units/Base.php';
require_once __DIR__ . '/InvoiceSchemaHelper.php';
require_once __DIR__ . '/InvoiceFixture.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\TimeInvoice\Controller\InvoiceController;
use Kanboard\Plugin\TimeInvoice\Helper\InvoiceHelper;

/** The draft rules the web form and the MCP tools share. */
class InvoiceDraftsTest extends Base
{
    use InvoiceFixture;

    private const FORM = [
        'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'granularity' => 'task', 'rate' => '80', 'tax_rate' => '0',
        'terms_days' => '30', 'client_name' => 'Globex', 'client_address' => '', 'client_email' => '', 'notes' => '',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->invoiceFixture();
        $this->container['helper']->register('invoice', InvoiceHelper::class);
    }

    private function controller(): InvoiceController
    {
        return new InvoiceController($this->container);
    }

    private function form(array $overrides = []): array
    {
        return $overrides + ['project_id' => (string) $this->projectId] + self::FORM;
    }

    private function badForms(): array
    {
        return [
            'impossible date' => [['start_date' => '2026-02-31'], 'YYYY-MM-DD'],
            'blank date'      => [['end_date' => ''], 'YYYY-MM-DD'],
            'free text date'  => [['start_date' => 'tomorrow'], 'YYYY-MM-DD'],
            'reversed range'  => [['start_date' => '2026-04-01'], 'YYYY-MM-DD'],
            'negative rate'   => [['rate' => '-1'], 'rate'],
            'endless rate'    => [['rate' => '1e309'], 'rate'],
            'tax over 100'    => [['tax_rate' => '101'], 'tax'],
            'terms over 365'  => [['terms_days' => '366'], 'terms'],
            'long client'     => [['client_name' => str_repeat('é', 201)], 'client name'],
            'long address'    => [['client_address' => str_repeat('a', 1001)], 'client address'],
            'long email'      => [['client_email' => str_repeat('a', 255)], 'client email'],
            'long notes'      => [['notes' => str_repeat('a', 5001)], 'notes'],
        ];
    }

    /** Catches: the old fallback, which saved this month in place of a bad date, and any dropped bound. */
    public function testTheFormShowsTheErrorAndSavesNothing(): void
    {
        foreach ($this->badForms() as $name => [$bad, $reason]) {
            $this->assertFormRefused($name, $bad, $reason);
        }
    }

    private function assertFormRefused(string $name, array $bad, string $reason): void
    {
        $answer = $this->post($this->controller(), 'saveDraft', $this->form($bad + ['client_name' => 'Typed by hand']));

        $this->assertSame([], $this->container['invoiceModel']->listByProject($this->projectId));
        $this->assertSame('', $answer->redirect, $name);
        $this->assertStringContainsStringIgnoringCase($reason, $answer->html, $name);
        if (! isset($bad['client_name'])) {
            $this->assertStringContainsString('Typed by hand', $answer->html, 'what was typed is still in the form');
        }

        $preview = $this->post($this->controller(), 'previewTotals', $this->form($bad));
        $this->assertSame(400, $preview->status);
        $this->assertStringContainsStringIgnoringCase($reason, $preview->json['error']);
    }

    public function testAGoodFormStillSavesAndTheLimitsThemselvesAreAllowed(): void
    {
        $answer = $this->post($this->controller(), 'saveDraft', $this->form([
            'tax_enabled' => '1', 'tax_rate' => '100', 'terms_days' => '365', 'client_name' => str_repeat('é', 200), 'notes' => str_repeat('a', 5000),
        ]));

        $this->assertNotSame('', $answer->redirect);
        $saved = $this->container['invoiceModel']->listByProject($this->projectId);
        $this->assertCount(1, $saved);
        $this->assertSame(['start' => '2026-03-01', 'end' => '2026-03-31'], $saved[0]['range']);
        $this->assertSame([80.0, 100.0, 365], [$saved[0]['rate'], $saved[0]['tax_rate'], $saved[0]['terms_days']]);
    }

    /** Catches: turning the completed-task detail back on, which reads descriptions nobody bills. */
    public function testASnapshotAsksForNoTaskDetail(): void
    {
        $drafts = $this->drafts();
        $snapshot = $drafts->snapshot([
            'project_id' => $this->projectId, 'range' => ['start' => '2026-03-01', 'end' => '2026-03-31'],
            'granularity' => 'week', 'rate' => 80.0, 'tax_enabled' => true, 'tax_rate' => 8.875,
        ], $this->manager);

        $calls = $this->container['timeReportModel']->calls;
        $this->assertSame([[$this->projectId, '2026-03-01', '2026-03-31', 'week', false, $this->manager]], array_map(static fn (array $c): array => array_slice($c, 0, 6), $calls));
        // 1.5 h = 120.00, 2.333333 h = 186.67, tax 8.875 % of 306.67 = 27.22
        $this->assertSame([306.67, 27.22, 333.89], [$snapshot['subtotal'], $snapshot['tax']['amount'], $snapshot['total']]);
    }

    /** Catches: adding dollars to euros, and counting drafts or paid invoices as outstanding. */
    public function testOutstandingIsPerCurrencyOnThePageToo(): void
    {
        $model = $this->container['invoiceModel'];
        $issue = function (string $code, string $symbol, float $total) use ($model): string {
            $id = $model->createDraft($this->projectId, $this->manager, []);
            $model->send($this->projectId, $id, ['issue_date' => '2026-03-31', 'currency' => ['code' => $code, 'symbol' => $symbol], 'total' => $total]);
            return $id;
        };
        $issue('USD', '$', 100.1);
        $issue('USD', '$', 0.2);
        $issue('EUR', '€', 50.0);
        $model->markPaid($this->projectId, $issue('GBP', '£', 9.0));
        $model->createDraft($this->projectId, $this->manager, ['total' => 999.0]);

        $expected = [
            ['currency' => 'EUR', 'symbol' => '€', 'total' => 50.0, 'invoices' => 1],
            ['currency' => 'USD', 'symbol' => '$', 'total' => 100.3, 'invoices' => 2],
        ];
        $this->assertSame($expected, $model->outstandingByCurrency([$this->projectId]));
        $this->assertSame([], $model->outstandingByCurrency([$this->project('Other')]));
        $this->assertSame([], $model->outstandingByCurrency([]));

        $html = $this->container['template']->render('TimeInvoice:invoice/list', [
            'project' => null, 'projects' => [], 'invoices' => [], 'outstanding' => $expected, 'missing_dependency' => false,
            'currency' => ['code' => 'USD', 'symbol' => '$'],
        ]);
        $this->assertStringContainsString('€50.00, $100.30', $html);
        $this->assertStringNotContainsString('150.3', $html);
    }

    public function testNothingOutstandingShowsZeroInTheDefaultCurrency(): void
    {
        $html = $this->container['template']->render('TimeInvoice:invoice/list', [
            'project' => null, 'projects' => [], 'invoices' => [], 'outstanding' => [], 'missing_dependency' => false,
            'currency' => ['code' => 'GBP', 'symbol' => '£'],
        ]);
        $this->assertStringContainsString('£0.00', $html);
    }
}
