<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavPeekTestCase extends PhabricatorTestCase {

  private function newDictionary(array $overrides = array()) {
    return $overrides + array(
      'type' => 'diff',
      'revisionID' => 12,
      'diffID' => 34,
      'changesetID' => 56,
      'side' => 'new',
      'line' => 78,
      'endLine' => 90,
    );
  }

  public function testTargetRoundTrip() {
    $dictionary = $this->newDictionary();
    $target = CodeNavTarget::newFromDictionary($dictionary);
    $this->assertTrue($target instanceof CodeNavDiffTarget);
    $this->assertEqual($dictionary, $target->toDictionary());

    // The browser may send numbers as strings.
    $target = CodeNavTarget::newFromDictionary(
      $this->newDictionary(array('line' => '78', 'endLine' => null)));
    $this->assertEqual(78, $target->getLine());
    $this->assertEqual(null, $target->getEndLine());
  }

  public function testInvalidTargets() {
    $invalid = array(
      'not a dictionary' => 'diff',
      'no type' => array('line' => 1),
      'unknown type' => $this->newDictionary(array('type' => 'file')),
      // Searchfox targets can't be read back; nothing could be done with
      // them.
      'searchfox' => array(
        'type' => 'searchfox',
        'tree' => 'firefox-main',
        'path' => 'dom/base/Element.h',
        'line' => 1,
      ),
      'bad side' => $this->newDictionary(array('side' => 'left')),
      'zero line' => $this->newDictionary(array('line' => 0)),
      'negative ID' => $this->newDictionary(array('diffID' => -34)),
      'float ID' => $this->newDictionary(array('changesetID' => 5.5)),
      'ID with junk' => $this->newDictionary(array('revisionID' => '12abc')),
      'array ID' => $this->newDictionary(array('revisionID' => array(12))),
      'missing ID' => array_diff_key(
        $this->newDictionary(),
        array('changesetID' => true)),
      'bad end line' => $this->newDictionary(array('endLine' => 'x')),
    );

    foreach ($invalid as $label => $dictionary) {
      $this->assertEqual(
        null,
        CodeNavTarget::newFromDictionary($dictionary),
        $label);
    }
  }

  // Hunk lines "ctx 1", "ctx 2", ... for context lines on both sides.
  private function newContext($first, $count) {
    $lines = array();
    for ($ii = 0; $ii < $count; $ii++) {
      $lines[] = ' ctx '.($first + $ii)."\n";
    }
    return $lines;
  }

  private function getNumbers(CodeNavPeekSnippet $snippet, $side) {
    return ipull($snippet->getRows(), $side);
  }

  public function testRowsFromHunks() {
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 10,
        'newOffset' => 10,
        'lines' => array(
          " a\n",
          "-b\n",
          "+B\n",
          "+C\n",
          " d\n",
          "\\ No newline at end of file\n",
        ),
      ),
    ));
    $this->assertEqual(array(10, 11, null, null, 12), ipull($rows, 'old'));
    $this->assertEqual(array(10, null, 11, 12, 13), ipull($rows, 'new'));
    $this->assertEqual(array(' ', '-', '+', '+', ' '), ipull($rows, 'type'));
    $this->assertEqual('B', $rows[2]['text']);
  }

  public function testDefinitionWithChangedSignature() {
    // The definition is new lines 5-8; its old signature was line 5.
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => array_merge(
          $this->newContext(1, 4),
          array(
            "-void F(int a) {\n",
            "+void F(int a,\n",
            "+       bool b) {\n",
          ),
          $this->newContext(6, 2),
          $this->newContext(8, 5)),
      ),
    ));

    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 5, 8);
    // The removed old signature right before the first line is included,
    // and four rows of context on either side.
    $this->assertEqual(
      array(' ', ' ', ' ', ' ', '-', '+', '+', ' ', ' ', ' ', ' ', ' ', ' '),
      ipull($snippet->getRows(), 'type'));
    $this->assertEqual(
      array(1, 2, 3, 4, 5, null, null, 6, 7, 8, 9, 10, 11),
      $this->getNumbers($snippet, 'old'));
    $this->assertEqual(
      array(1, 2, 3, 4, null, 5, 6, 7, 8, 9, 10, 11, 12),
      $this->getNumbers($snippet, 'new'));
    $this->assertTrue($snippet->isTargetRow($snippet->getRows()[5]));
    $this->assertEqual(0, $snippet->getMoreAbove());
    $this->assertEqual(1, $snippet->getMoreBelow());
    $this->assertFalse($snippet->getIsIncomplete());
  }

  public function testDefinitionWithInterleavedRows() {
    // New lines 3-9 are a definition; inside it, old line 5 was replaced.
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => array_merge(
          $this->newContext(1, 4),
          array("-old 5\n", "-old 6\n", "+new 5\n"),
          $this->newContext(7, 8)),
      ),
    ));

    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 3, 9);
    $this->assertEqual(
      array(1, 2, 3, 4, null, null, 5, 6, 7, 8, 9, 10, 11, 12, 13),
      $this->getNumbers($snippet, 'new'));
    $this->assertEqual(
      array(1, 2, 3, 4, 5, 6, null, 7, 8, 9, 10, 11, 12, 13, 14),
      $this->getNumbers($snippet, 'old'));
  }

  public function testRemovedDefinition() {
    // Old lines 3-5 were removed and replaced by one new line.
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => array_merge(
          $this->newContext(1, 2),
          array("-a\n", "-b\n", "-c\n", "+x\n"),
          $this->newContext(6, 3)),
      ),
    ));

    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'old', 3, 5);
    // What replaced it, right after its last line, is included.
    $this->assertEqual(
      array(' ', ' ', '-', '-', '-', '+', ' ', ' ', ' '),
      ipull($snippet->getRows(), 'type'));
    $this->assertEqual('old', $snippet->getSide());
    $this->assertTrue($snippet->isTargetRow($snippet->getRows()[2]));
  }

  public function testLongReplacedDefinitionDoesNotHideTheTarget() {
    // A 60-line function was replaced by a two-line one, new lines 5-6.
    $removed = array();
    for ($ii = 5; $ii <= 64; $ii++) {
      $removed[] = "-old {$ii}\n";
    }
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => array_merge(
          $this->newContext(1, 4),
          $removed,
          array("+new 5\n", "+new 6\n"),
          $this->newContext(65, 5)),
      ),
    ));

    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 5, 6);
    $shown = $snippet->getRows();
    $this->assertTrue(count($shown) <= CodeNavPeekSnippet::MAX_ROWS);
    $targets = array_filter($shown, array($snippet, 'isTargetRow'));
    $this->assertEqual(1, count($targets));
    $this->assertEqual(
      array(5, 6, 7, 8, 9, 10),
      array_values(array_filter($this->getNumbers($snippet, 'new'))),
      pht('All of the definition and its context.'));
    $this->assertEqual(
      CodeNavPeekSnippet::MAX_LEADING_ROWS + CodeNavPeekSnippet::CONTEXT_ROWS,
      count(array_filter(ipull($shown, 'type'), function ($type) {
        return $type === CodeNavPeekSnippet::TYPE_REMOVED;
      })));
    $this->assertEqual(64 - 14, $snippet->getMoreAbove());
  }

  public function testUseHasContext() {
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => array_merge(
          $this->newContext(1, 20),
          array("-gone\n", "+use(x);\n"),
          $this->newContext(21, 20)),
      ),
    ));

    // Four rows on either side, whatever their type.
    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 21, null);
    $this->assertEqual(
      array(18, 19, 20, null, 21, 22, 23, 24, 25),
      $this->getNumbers($snippet, 'new'));
    $this->assertEqual(16, $snippet->getMoreBelow());

    // At the start of a file.
    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 2, null);
    $this->assertEqual(
      array(1, 2, 3, 4, 5, 6),
      $this->getNumbers($snippet, 'new'));
  }

  public function testLongDefinitionIsCut() {
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => $this->newContext(1, 200),
      ),
    ));

    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 10, 109);
    $this->assertEqual(
      CodeNavPeekSnippet::MAX_ROWS,
      count($snippet->getRows()));
    // Four rows of context, then the first rows of the definition.
    $this->assertEqual(6, head($snippet->getRows())['new']);
    $this->assertEqual(5, $snippet->getMoreAbove());
    $this->assertEqual(155, $snippet->getMoreBelow());
    $this->assertFalse($snippet->getHasGapAbove());
    $this->assertFalse($snippet->getHasGapBelow());
    $this->assertFalse($snippet->getIsIncomplete());
  }

  public function testSnippetGrows() {
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => $this->newContext(1, 200),
      ),
    ));

    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 100, null, 3, 20);
    $this->assertEqual(93, head($snippet->getRows())['new']);
    $this->assertEqual(124, last($snippet->getRows())['new']);
    $this->assertEqual(92, $snippet->getMoreAbove());
    $this->assertEqual(76, $snippet->getMoreBelow());
    $this->assertEqual(3, $snippet->getAbove());
    $this->assertEqual(20, $snippet->getBelow());

    // Growing past the hunk stops at it.
    $snippet = CodeNavPeekSnippet::newFromRows(
      $rows,
      'new',
      100,
      null,
      1000,
      1000);
    $this->assertEqual(200, count($snippet->getRows()));
    $this->assertEqual(0, $snippet->getMoreAbove());
    $this->assertEqual(0, $snippet->getMoreBelow());
  }

  public function testRowsStayInTheirHunk() {
    // A diff with little context: two hunks with a gap between them.
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 20,
        'newOffset' => 20,
        'lines' => $this->newContext(20, 11),
      ),
      array(
        'oldOffset' => 40,
        'newOffset' => 40,
        'lines' => $this->newContext(40, 6),
      ),
    ));

    // The definition runs past what the hunk shows.
    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 25, 42);
    $this->assertEqual(
      array(21, 22, 23, 24, 25, 26, 27, 28, 29, 30),
      $this->getNumbers($snippet, 'new'));
    $this->assertTrue($snippet->getIsIncomplete());
    $this->assertEqual(1, $snippet->getMoreAbove());
    $this->assertEqual(0, $snippet->getMoreBelow());
    // The file goes on before line 20 and after line 30.
    $this->assertTrue($snippet->getHasGapAbove());
    $this->assertTrue($snippet->getHasGapBelow());

    // A use near the edge of a hunk only shows its own hunk.
    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 41, null);
    $this->assertEqual(
      array(40, 41, 42, 43, 44, 45),
      $this->getNumbers($snippet, 'new'));
    $this->assertFalse($snippet->getIsIncomplete());
    $this->assertTrue($snippet->getHasGapAbove());
    // Whether the file ends after the last hunk isn't known.
    $this->assertFalse($snippet->getHasGapBelow());

    // The target's own line isn't known.
    $this->assertEqual(
      null,
      CodeNavPeekSnippet::newFromRows($rows, 'new', 35, null));
  }

  public function testViewRendersDiffRows() {
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 1,
        'newOffset' => 1,
        'lines' => array(" a\n", "-b\n", "+c\n", " d\n"),
      ),
    ));
    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 2, null);

    $markup = hsprintf(
      '%s',
      id(new CodeNavPeekView())
        ->setViewer(PhabricatorUser::getOmnipotentUser())
        ->setPath('x.txt')
        ->setMonogram('D7')
        ->setSnippet($snippet));
    $markup = phutil_escape_html($markup);

    $this->assertTrue(strpos($markup, 'codenav-peek-removed') !== false);
    $this->assertTrue(strpos($markup, 'codenav-peek-added') !== false);
    $this->assertTrue(strpos($markup, 'D7') !== false);
    $this->assertTrue(strpos($markup, '<code>x.txt</code>') !== false);
    // All of the file is shown, so there is nothing more to show.
    $this->assertTrue(strpos($markup, 'codenav-peek-more') === false);
  }

  public function testViewRendersMoreLinks() {
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 50,
        'newOffset' => 50,
        'lines' => $this->newContext(50, 100),
      ),
    ));
    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 140, null, 0, 0);

    $markup = phutil_escape_html(hsprintf(
      '%s',
      id(new CodeNavPeekView())
        ->setViewer(PhabricatorUser::getOmnipotentUser())
        ->setPath('x.txt')
        ->setSnippet($snippet)));

    // 86 rows above: 20 more, or all of them.
    $this->assertTrue(
      strpos($markup, 'data-above="20" data-below="0"') !== false);
    $this->assertTrue(
      strpos($markup, 'data-above="86" data-below="0"') !== false);
    $this->assertTrue(strpos($markup, 'Show All 86 Lines') !== false);
    // Clicking them must not close the popover.
    $this->assertTrue(strpos($markup, 'data-sigil="keep-open"') !== false);
    // 5 rows below: only all of them.
    $this->assertTrue(
      strpos($markup, 'data-above="0" data-below="5"') !== false);
    $this->assertTrue(strpos($markup, 'Show All 5 Lines') !== false);
  }

  public function testViewSaysContextIsMissing() {
    $rows = CodeNavPeekSnippet::newRowsFromHunkSpecs(array(
      array(
        'oldOffset' => 50,
        'newOffset' => 50,
        'lines' => $this->newContext(50, 5),
      ),
    ));
    $snippet = CodeNavPeekSnippet::newFromRows($rows, 'new', 52, null);

    $markup = phutil_escape_html(hsprintf(
      '%s',
      id(new CodeNavPeekView())
        ->setViewer(PhabricatorUser::getOmnipotentUser())
        ->setPath('x.txt')
        ->setSnippet($snippet)));

    $this->assertEqual(1, substr_count($markup, 'Context not available.'));
    $this->assertTrue(strpos($markup, 'codenav-peek-expand') === false);
  }
}
