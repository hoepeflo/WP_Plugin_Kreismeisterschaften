<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Support;

use KSV\KMM\Support\MailHtml;
use PHPUnit\Framework\TestCase;

final class MailHtmlTest extends TestCase {

	public function test_zugangslink_wird_echter_link(): void {
		$url = 'https://www.ksv-fallingbostel.de/km-meldung/zugang/' . str_repeat('ab', 32) . '/';
		$html = MailHtml::aus_text("Guten Tag,\n\nhier ist Ihr Zugang:\n\n" . $url . "\n\nGruß");
		$this->assertStringContainsString('<a href="' . $url . '"', $html);
		$this->assertStringContainsString('>' . $url . '</a>', $html);
		$this->assertSame(4, substr_count($html, '<p'), 'Leerzeilen trennen Absätze');
	}

	public function test_satzzeichen_am_ende_gehoeren_nicht_zur_adresse(): void {
		$html = MailHtml::aus_text('Falls nicht, unter https://example.org/km-meldung/link-anfordern/. Danke');
		$this->assertStringContainsString('<a href="https://example.org/km-meldung/link-anfordern/"', $html);
		$this->assertStringContainsString('</a>. Danke', $html);
	}

	public function test_text_wird_maskiert_und_zeilen_bleiben(): void {
		$html = MailHtml::aus_text("SV <Test> & Co\n- Zeile 2", 'Betreff & mehr');
		$this->assertStringContainsString('SV &lt;Test&gt; &amp; Co<br>', $html);
		$this->assertStringContainsString('- Zeile 2', $html);
		$this->assertStringContainsString('<title>Betreff &amp; mehr</title>', $html);
		$this->assertStringNotContainsString('<Test>', $html);
	}

	public function test_mehrere_links_in_einer_zeile(): void {
		$html = MailHtml::aus_text('Erst http://a.example/x, dann https://b.example/y?z=1&w=2');
		$this->assertSame(2, substr_count($html, '<a href='));
		$this->assertStringContainsString('href="https://b.example/y?z=1&amp;w=2"', $html);
	}
}
