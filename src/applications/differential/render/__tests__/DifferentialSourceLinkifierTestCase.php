<?php

final class DifferentialSourceLinkifierTestCase
  extends PhabricatorTestCase {

  private function link($href, $text = null) {
    if ($text === null) {
      $text = $href;
    }

    return
      '<a href="'.$href.'" class="differential-source-link" '.
      'target="_blank" rel="noreferrer noopener">'.$text.'</a>';
  }

  public function testLinkifyLine() {
    $cases = array(
      '' => '',
      'foo' => 'foo',
      'a://b' => 'a://b',

      '// see https://example.com/spec' =>
        '// see '.$this->link('https://example.com/spec'),

      'http://example.com' =>
        $this->link('http://example.com'),

      'HTTPS://EXAMPLE.COM/' =>
        $this->link('HTTPS://EXAMPLE.COM/'),

      // Only text outside tags is linked.
      '<span class="c1"># https://x.example/a</span>' =>
        '<span class="c1"># '.$this->link('https://x.example/a').'</span>',

      '<span title="https://x.example/">y</span>' =>
        '<span title="https://x.example/">y</span>',

      // A URL ends at a tag.
      '<span>https://x.example/a</span><span>b</span>' =>
        '<span>'.$this->link('https://x.example/a').'</span><span>b</span>',

      // Escaped ampersands stay escaped exactly once.
      'https://x.example/?a=1&amp;b=2' =>
        $this->link(
          'https://x.example/?a=1&amp;b=2',
          'https://x.example/?a=1&amp;b=2'),

      // Quotes (escaped by the highlighter) delimit URLs.
      '&quot;https://x.example/z&quot;' =>
        '&quot;'.$this->link('https://x.example/z').'&quot;',

      '&#39;https://x.example/z&#39;' =>
        '&#39;'.$this->link('https://x.example/z').'&#39;',

      '&lt;https://x.example/z&gt;' =>
        '&lt;'.$this->link('https://x.example/z').'&gt;',

      // Trailing punctuation and unbalanced parens are not linked.
      '(see https://x.example/z).' =>
        '(see '.$this->link('https://x.example/z').').',

      'See https://x.example/z.' =>
        'See '.$this->link('https://x.example/z').'.',

      'https://x.example/z, and' =>
        $this->link('https://x.example/z').', and',

      'https://x.example/z:' =>
        $this->link('https://x.example/z').':',

      'https://en.wikipedia.org/wiki/A_(b)' =>
        $this->link('https://en.wikipedia.org/wiki/A_(b)'),

      'https://x.example/#frag' =>
        $this->link('https://x.example/#frag'),

      // Other protocols are not linked.
      'javascript://alert(1)' => 'javascript://alert(1)',
      'ftp://x.example/' => 'ftp://x.example/',
      'data://text/html' => 'data://text/html',

      // URLs must start at a word boundary.
      'xhttps://x.example/' => 'xhttps://x.example/',

      // A URL needs a domain.
      'https://' => 'https://',
      'https:///path' => 'https:///path',

      'https://a.example https://b.example' =>
        $this->link('https://a.example').' '.
        $this->link('https://b.example'),
    );

    foreach ($cases as $input => $expect) {
      $actual = DifferentialSourceLinkifier::linkifyLine($input);
      $this->assertEqual($expect, $actual, pht('Linkify: %s', $input));
    }
  }

  public function testLinkifySuspiciousCharacters() {
    $url = 'https://x.example/a';

    // URLs stop at characters which DifferentialChangesetParser marks as
    // suspicious, so the markers don't end up inside the "href".
    $stops = array(
      'NULL' => "\x00",
      'SOH' => "\x01",
      'ESC' => "\x1B",
      'US' => "\x1F",
      'TAB' => "\t",
      'DEL' => "\x7F",
      'NBSP' => "\xC2\xA0",
      'ZWS' => "\xE2\x80\x8B",
    );

    foreach ($stops as $name => $char) {
      $input = $url.$char.'b';
      $this->assertEqual(
        $this->link($url).$char.'b',
        DifferentialSourceLinkifier::linkifyLine($input),
        pht('URL stops at %s', $name));
    }

    // Other multibyte characters, including ones sharing a lead byte with
    // NBSP or ZWS, are still part of the URL.
    $keeps = array(
      'e-acute' => "\xC3\xA9",
      'section sign' => "\xC2\xA7",
      'en dash' => "\xE2\x80\x93",
      'snowman' => "\xE2\x98\x83",
    );

    foreach ($keeps as $name => $char) {
      $input = $url.$char.'b';
      $this->assertEqual(
        $this->link($input),
        DifferentialSourceLinkifier::linkifyLine($input),
        pht('URL includes %s', $name));
    }
  }

  public function testSuspiciousCharacterMarkersStayOutsideLinks() {
    // Regression test: the parser replaces suspicious characters in the
    // rendered line with "<span />" tags. This must not happen inside the
    // "href" attribute.
    $method = new ReflectionMethod(
      'DifferentialChangesetParser',
      'adjustRenderedLineForDisplay');
    $parser = new DifferentialChangesetParser();

    $chars = array(
      'SOH' => "\x01",
      'DEL' => "\x7F",
      'NBSP' => "\xC2\xA0",
      'ZWS' => "\xE2\x80\x8B",
    );

    foreach ($chars as $name => $char) {
      $line = '# https://x.example/a'.$char.'b';
      $linked = DifferentialSourceLinkifier::linkifyLine($line);
      $result = phutil_string_cast($method->invoke($parser, $linked));

      $matches = null;
      preg_match('/href="([^"]*)"/', $result, $matches);
      $this->assertEqual(
        'https://x.example/a',
        idx($matches, 1),
        pht('Link target with %s', $name));

      $this->assertTrue(
        strpos($result, '</a><span data-copy-text=') !== false,
        pht('Marker for %s follows the link', $name));
    }
  }

  public function testLinkifySafeHTML() {
    $input = phutil_safe_html('https://x.example/');
    $actual = DifferentialSourceLinkifier::linkifyLine($input);

    $this->assertTrue($actual instanceof PhutilSafeHTML);
    $this->assertEqual(
      $this->link('https://x.example/'),
      $actual->getHTMLContent());
  }

  public function testLinkifyWithIntralineDiff() {
    // The intraline diff is applied after links are inserted. A change
    // starting in the middle of the URL must keep the markup balanced and
    // the visible text unchanged.
    $line = '<span class="c1"># https://x.example/old.html</span>';
    $text = '# https://x.example/old.html';

    $linked = DifferentialSourceLinkifier::linkifyLine($line);

    // Highlight "old" (offset 20, length 3).
    $intra = array(
      array(0, 20),
      array(1, 3),
      array(0, strlen($text) - 23),
    );

    $result = PhabricatorDifferenceEngine::applyIntralineDiff(
      $linked,
      $intra);

    $this->assertEqual(
      '<span class="c1"># '.
      '<a href="https://x.example/old.html" '.
      'class="differential-source-link" '.
      'target="_blank" rel="noreferrer noopener">'.
      'https://x.example/<span class="bright">old</span>.html'.
      '</a></span>',
      $result);

    $this->assertEqual($text, strip_tags($result));
  }

}
