<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavScopeRangesTestCase extends PhabricatorTestCase {

  private function newAnalysis(array $scopes) {
    return CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'scopes' => $scopes,
    ));
  }

  private function newScope($kind, $key, $line, $end_line) {
    return array(
      'kind' => $kind,
      'key' => $key,
      'line' => $line,
      'endLine' => $end_line,
    );
  }

  // Lines "first" to "first + count - 1" of a file: all of an added
  // file, or a hunk of unchanged lines of a longer one.
  private function newText($first, $count, $is_whole_file) {
    $lines = array();
    for ($ii = 0; $ii < $count; $ii++) {
      $lines[] = ($is_whole_file ? '+' : ' ').'line '.($first + $ii);
    }
    if ($is_whole_file) {
      return CodeNavChangesetText::newFromHunks(
        array(CodeNavChangesetTextTestCase::newHunk(0, 1, $lines)),
        DifferentialChangeType::TYPE_ADD);
    }
    return CodeNavChangesetText::newFromHunks(
      array(CodeNavChangesetTextTestCase::newHunk($first, $first, $lines)));
  }

  public function testRanges() {
    $analysis = $this->newAnalysis(array(
      $this->newScope('namespace', 'cpp:mozilla', 1, 100),
      $this->newScope('class', 'cpp:mozilla::dom::Foo', 3, 40),
      $this->newScope('function', 'cpp:mozilla::dom::Foo::Bar', 10, 30),
      $this->newScope('lambda', null, 12, 14),
      $this->newScope('function', 'cpp:mozilla::dom::Foo::Baz', 50, 50),
    ));

    $ranges = CodeNavScopeRanges::newFromAnalyses(
      array('new' => $analysis),
      $this->newText(1, 100, true));

    $this->assertEqual(array('new'), array_keys($ranges));
    $this->assertEqual(
      array(
        array(3, 40, 'class', 'Show Class dom::Foo'),
        array(10, 30, 'function', 'Show Foo::Bar()'),
      ),
      $ranges['new'],
      pht(
        'Functions and classes that span lines; not namespaces, lambdas '.
        'or one-line functions.'));
  }

  public function testOnlyKnownLinesWithoutTheWholeFile() {
    $analysis = $this->newAnalysis(array(
      $this->newScope('function', 'cpp:A', 12, 18),
      $this->newScope('function', 'cpp:B', 25, 40),
    ));

    // The hunk has lines 10 to 30 of a longer file, and changes line 15
    // of A and line 27 of B.
    $lines = array();
    for ($ii = 10; $ii <= 30; $ii++) {
      if ($ii === 15 || $ii === 27) {
        $lines[] = '-line '.$ii;
        $lines[] = '+LINE '.$ii;
      } else {
        $lines[] = ' line '.$ii;
      }
    }
    $text = CodeNavChangesetText::newFromHunks(
      array(CodeNavChangesetTextTestCase::newHunk(10, 10, $lines)));

    $ranges = CodeNavScopeRanges::newFromAnalyses(
      array('old' => $analysis, 'new' => $analysis),
      $text);

    $this->assertEqual(
      array(array(12, 18, 'function', 'Show A()')),
      $ranges['new'],
      pht('B goes on past what the diff has.'));
    $this->assertEqual($ranges['new'], $ranges['old']);
  }

  public function testOverloadsAreTheirOwn() {
    // Two overloads of Bar share their name. Only the second loses a line.
    $scopes = array(
      $this->newScope('function', 'cpp:Foo::Bar', 1, 5),
      $this->newScope('function', 'cpp:Foo::Bar', 7, 12),
    );
    $old = $this->newAnalysis($scopes);
    $new = $this->newAnalysis(array(
      $this->newScope('function', 'cpp:Foo::Bar', 1, 5),
      $this->newScope('function', 'cpp:Foo::Bar', 7, 11),
    ));

    $lines = array();
    for ($ii = 1; $ii <= 12; $ii++) {
      $lines[] = (($ii === 9) ? '-' : ' ').'line '.$ii;
    }
    $text = CodeNavChangesetText::newFromHunks(
      array(CodeNavChangesetTextTestCase::newHunk(1, 1, $lines)));

    $ranges = CodeNavScopeRanges::newFromAnalyses(
      array('old' => $old, 'new' => $new),
      $text);
    $this->assertEqual(array(array(7, 12)), $this->getLines($ranges['old']));
    $this->assertEqual(
      array(array(7, 11)),
      $this->getLines($ranges['new']),
      pht('The second overload, paired by its place among them.'));

    // With an overload added, they can't be paired: only what changed on
    // a side counts there.
    $new = $this->newAnalysis(array(
      $this->newScope('function', 'cpp:Foo::Bar', 1, 5),
      $this->newScope('function', 'cpp:Foo::Bar', 7, 11),
      $this->newScope('function', 'cpp:Foo::Bar', 13, 15),
    ));
    $ranges = CodeNavScopeRanges::newFromAnalyses(
      array('old' => $old, 'new' => $new),
      $text);
    $this->assertEqual(array(), $this->getLines($ranges['new']));
  }

  private function getLines(array $ranges) {
    $out = array();
    foreach ($ranges as $range) {
      $out[] = array($range[0], $range[1]);
    }
    return $out;
  }

  public function testOnlyChangedFunctions() {
    // Like removing a function between two others: the hidden lines above
    // the removal end in the function before it, which isn't changed.
    // B is removed; C loses a line.
    $old = $this->newAnalysis(array(
      $this->newScope('class', 'cpp:K', 1, 40),
      $this->newScope('function', 'cpp:K::A', 2, 10),
      $this->newScope('function', 'cpp:K::B', 12, 15),
      $this->newScope('function', 'cpp:K::C', 17, 25),
    ));
    $new = $this->newAnalysis(array(
      $this->newScope('class', 'cpp:K', 1, 35),
      $this->newScope('function', 'cpp:K::A', 2, 10),
      $this->newScope('function', 'cpp:K::C', 12, 19),
    ));

    $lines = array();
    for ($ii = 1; $ii <= 40; $ii++) {
      if (($ii >= 11 && $ii <= 15) || $ii === 20) {
        $lines[] = '-line '.$ii;
      } else {
        $lines[] = ' line '.$ii;
      }
    }
    $text = CodeNavChangesetText::newFromHunks(
      array(CodeNavChangesetTextTestCase::newHunk(1, 1, $lines)));

    $ranges = CodeNavScopeRanges::newFromAnalyses(
      array('old' => $old, 'new' => $new),
      $text);

    $this->assertEqual(
      array('Show Class K', 'Show K::C()'),
      ipull($ranges['new'], 3),
      pht('C only lost lines, so it is changed on the new side too.'));
    $this->assertEqual(
      array('Show Class K', 'Show K::B()', 'Show K::C()'),
      ipull($ranges['old'], 3));
  }
}
