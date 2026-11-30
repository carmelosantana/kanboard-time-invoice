<?php

namespace Kanboard\Plugin\TimeInvoice\Test;

require_once 'tests/units/Base.php';

use Dom\HTMLDocument;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Plugin\TimeInvoice\Plugin;
use KanboardTests\units\Base;

class SettingsContractTest extends Base
{
    public function testSettingsPageFollowsTheSplitContract(): void
    {
        $document = $this->renderSettings([
            'business' => ['name' => 'Example Studio', 'address' => "1 Main Street\nNewburgh", 'email' => 'billing@example.com'],
            'currency' => ['code' => 'USD', 'symbol' => '$'],
            'rate' => 125.5,
            'tax_enabled' => true,
            'tax_rate' => 8.875,
            'terms_days' => 30,
            'terms' => 'Thank you.',
            'number_format' => 'INV-{YYYY}-{seq}',
            'ai_style' => 'Use a concise tone.',
        ]);

        $pages = $document->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages, 'Expected one settings-page');
        $page = $pages->item(0);
        $this->assertSame('split', $page->getAttribute('data-layout'));
        $this->assertCount(0, $document->querySelectorAll('[style]'));

        $forms = $document->querySelectorAll('form');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $this->assertTrue($form->hasAttribute('data-settings-form'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));

        $expectedSections = [
            'Business' => ['business_name' => 'md', 'business_address' => 'full', 'business_email' => 'md'],
            'Money' => ['currency_code' => 'xs', 'currency_symbol' => 'xs', 'rate' => 'sm',
                'tax_enabled' => null, 'tax_rate' => 'xs', 'terms_days' => 'xs'],
            'Invoices' => ['terms' => 'full', 'number_format' => 'md', 'ai_style' => 'full'],
        ];
        $sections = $form->querySelectorAll('section[data-slot="settings-section"]');
        $this->assertCount(3, $sections);
        $this->assertCount(12, $form->querySelectorAll('[data-slot="setting"]'));
        foreach ($sections as $section) {
            $title = trim($section->querySelector('header > h3')?->textContent ?? '');
            $this->assertArrayHasKey($title, $expectedSections);
            $fields = $expectedSections[$title];
            $this->assertCount(count($fields), $section->querySelectorAll('[data-slot="setting"]'));
            foreach ($fields as $name => $width) {
                $control = $section->querySelector('[data-part="control"] [name="' . $name . '"]');
                $this->assertNotNull($control, $name);
                $row = $control->closest('[data-slot="setting"]');
                $this->assertNotNull($row, $name);
                $description = $row->querySelector('[data-part="desc"].form-help');
                $this->assertNotNull($description, $name);
                $this->assertNotSame('', trim($description->textContent), $name);
                $this->assertNotSame('', $description->id, $name);
                $this->assertContains($description->id, explode(' ', $control->getAttribute('aria-describedby') ?? ''), $name);
                $this->assertNotNull($row->querySelector('label[for="' . $control->id . '"]'), $name);
                $this->assertSame($width, $row->getAttribute('data-width'), $name);
            }
        }
        $this->assertNotNull($form->querySelector('[data-kind="toggle"] input[name="tax_enabled"][data-slot="switch"][role="switch"][checked]'));
        $unit = $form->querySelector('input[name="terms_days"]')?->closest('[data-part="with-unit"]');
        $this->assertSame('days', trim($unit?->textContent ?? ''));
    }

    public function testSaveBarRendersWithoutHarbor(): void
    {
        $document = $this->renderSettings();
        $this->assertCount(1, $document->querySelectorAll('[data-slot="save-bar"]'));
        $bar = $document->querySelector('form > [data-slot="save-bar"].form-actions:last-child');
        $this->assertNotNull($bar);
        $this->assertSame('All changes saved', trim($bar->querySelector('span[data-part="state"][role="status"]')?->textContent ?? ''));
        $this->assertSame('Discard', trim($bar->querySelector('button[type="button"][data-action="discard"]')?->textContent ?? ''));
        $this->assertSame('Save', trim($bar->querySelector('button[type="submit"]')?->textContent ?? ''));
    }

    public function testNumericSettingsDescribeTheirErrorElements(): void
    {
        $document = $this->renderSettings();
        $this->assertCount(3, $document->querySelectorAll('[data-part="error"]'));
        foreach (['rate', 'tax_rate', 'terms_days'] as $name) {
            $control = $document->querySelector('input[name="' . $name . '"]');
            $row = $control->closest('[data-slot="setting"]');
            $description = $row->querySelector('[data-part="desc"]');
            $error = $row->querySelector('[data-part="error"][hidden]');
            $this->assertNotNull($error, $name);
            $this->assertNotSame('', $error->id, $name);
            $this->assertSame($error, $document->getElementById($error->id), $name);
            $this->assertSame(
                [$description->id, $error->id],
                explode(' ', $control->getAttribute('aria-describedby') ?? ''),
                $name
            );
        }
    }

    public function testSettingsModuleIsLimitedToTimeInvoiceSettings(): void
    {
        $hook = new Hook();
        $this->container['hook'] = $hook;
        (new Plugin($this->container))->initialize();

        foreach ([
            ['TimeInvoiceSettingsController', 'TimeInvoice', ['settings']],
            ['ProjectSettingsController', 'TimeInvoice', []],
            ['ConfigController', null, []],
            ['TimeInvoiceSettingsController', 'OtherPlugin', []],
        ] as [$controller, $plugin, $expected]) {
            $modules = [];
            $this->assertSame($expected, $hook->merge('kit:modules', $modules, [$controller, $plugin]));
        }
    }

    private function renderSettings(array $values = []): HTMLDocument
    {
        $template = $this->container['template'];
        $html = $template->render('TimeInvoice:invoice/settings', ['values' => $values]);
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }
}
