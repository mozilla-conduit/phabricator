<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavItemTestCase extends PhabricatorTestCase {

  private function newDiffTarget() {
    return id(new CodeNavDiffTarget())
      ->setRevisionID(12)
      ->setDiffID(34)
      ->setChangesetID(56)
      ->setSide('new')
      ->setLine(78);
  }

  public function testDiffTarget() {
    $target = $this->newDiffTarget();
    $this->assertEqual('/D12?id=34#C56NL78', $target->getURI());
    $this->assertFalse($target->isExternal());
    $this->assertEqual(
      array(
        'type' => 'diff',
        'revisionID' => 12,
        'diffID' => 34,
        'changesetID' => 56,
        'side' => 'new',
        'line' => 78,
        'endLine' => null,
      ),
      $target->toDictionary());

    $target->setSide('old')->setIsOnPage(true);
    $this->assertEqual('#C56OL78', $target->getURI());

    // Anything but "old" is the new side.
    $target->setSide('bogus');
    $this->assertEqual('new', $target->getSide());
  }

  public function testDiffTargetEndLine() {
    $target = $this->newDiffTarget()->setEndLine(90);
    $this->assertEqual(90, $target->getEndLine());

    // An end at or before the start is just the one line.
    $target->setEndLine(78);
    $this->assertEqual(null, $target->getEndLine());
    $target->setEndLine(null);
    $this->assertEqual(null, $target->getEndLine());
  }

  public function testItems() {
    $location = CodeNavItem::newLocation('Definition', $this->newDiffTarget())
      ->addDetail('dom/Foo.cpp:78');
    $this->assertEqual(CodeNavItem::TYPE_LOCATION, $location->getType());
    $this->assertEqual('fa-code', $location->getIcon());
    $this->assertEqual('/D12?id=34#C56NL78', $location->getHref());
    $this->assertFalse($location->isExternal());
    $this->assertEqual(array('dom/Foo.cpp:78'), $location->getDetails());

    $link = CodeNavItem::newLink('Search', 'https://example.com/', 'fa-search')
      ->setIsExternal(true);
    $this->assertEqual('https://example.com/', $link->getHref());
    $this->assertTrue($link->isExternal());
    $this->assertEqual(null, $link->getTarget());

    $message = CodeNavItem::newMessage('Nothing found.');
    $this->assertEqual('fa-info-circle', $message->getIcon());
    $this->assertEqual(null, $message->getHref());
  }

  public function testSymbols() {
    // Symbols are escaped and marked. Plain text arguments next to them,
    // e.g. revision titles, are escaped too.
    $this->assertEqual(
      'Definition of <code class="codenav-symbol">a&lt;b&gt;::c</code> in '.
        'x &lt;y&gt;',
      hsprintf(
        '%s',
        pht('Definition of %s in %s', CodeNavItem::symbol('a<b>::c'), 'x <y>'))
        ->getHTMLContent());
  }

  public function testRendering() {
    $view = id(new CodeNavPopoverView())
      ->setViewer(new PhabricatorUser())
      ->setItems(array(
        CodeNavItem::newLabel('Section'),
        CodeNavItem::newLocation('Definition <of> Foo', $this->newDiffTarget())
          ->addDetail('dom/Foo.cpp:78'),
        CodeNavItem::newMessage('Nothing else.'),
      ));
    $markup = hsprintf('%s', $view)->getHTMLContent();

    $this->assertTrue(strpos($markup, 'codenav-popover') !== false);
    $this->assertTrue(strpos($markup, 'Section') !== false);
    // Titles are escaped, details are shown below them.
    $this->assertTrue(strpos($markup, 'Definition &lt;of&gt; Foo') !== false);
    $this->assertTrue(
      strpos($markup, 'class="codenav-entry-detail">dom/Foo.cpp:78') !== false);
    $this->assertTrue(strpos($markup, '/D12?id=34#C56NL78') !== false);
    // Items with a target say so, for the browser.
    $this->assertTrue(strpos($markup, 'data-sigil="codenav-item"') !== false);
    $this->assertTrue(strpos($markup, 'Nothing else.') !== false);
  }

  public function testNothingFound() {
    // Without items, the popover says so rather than staying empty.
    $markup = hsprintf(
      '%s',
      id(new CodeNavPopoverView())
        ->setViewer(new PhabricatorUser())
        ->setName('IsHTMLWhitespace')
        ->setItems(array()))
      ->getHTMLContent();
    $this->assertTrue(
      strpos(
        $markup,
        'Nothing found for '.
          '<code class="codenav-symbol">IsHTMLWhitespace</code>.') !== false);
  }
}
