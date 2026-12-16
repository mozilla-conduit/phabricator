<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavBlockHeadersTestCase extends PhabricatorTestCase {

  private function newScope($kind, $key, $line, $end_line) {
    return array(
      'kind' => $kind,
      'key' => $key,
      'line' => $line,
      'endLine' => $end_line,
    );
  }

  public function testHeaders() {
    $file = array(
      'namespace mozilla {',
      '',
      'NS_IMETHODIMP',
      'Foo::Bar(int a) {',
      '  if (a) {',
      '    g();',
      '  } else if (a > 1) {',
      '    h();',
      '  } else {',
      "\tk();",
      '  }',
      '  if (a) g();',
      '}',
      '',
      '}  // namespace mozilla',
    );
    $analysis = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'definitions' => array(
        CodeNavDiffAnalysisEngineTestCase::newDefinition(
          'cpp:mozilla::Foo::Bar',
          4,
          array('kind' => 'method', 'endLine' => 13)),
      ),
      'scopes' => array(
        $this->newScope('namespace', 'cpp:mozilla', 1, 15),
        $this->newScope('function', 'cpp:mozilla::Foo::Bar', 3, 13),
        $this->newScope('block', null, 5, 7),
        $this->newScope('block', null, 7, 9),
        $this->newScope('block', null, 7, 11),
        $this->newScope('block', null, 9, 11),
      ),
    ));

    $lines = array();
    foreach ($file as $line) {
      $lines[] = '+'.$line;
    }
    $text = CodeNavChangesetText::newFromHunks(
      array(CodeNavChangesetTextTestCase::newHunk(0, 1, $lines)),
      DifferentialChangeType::TYPE_ADD);

    $headers = CodeNavBlockHeaders::newFromAnalyses(
      array('new' => $analysis),
      $text);

    $this->assertEqual(array('new'), array_keys($headers));
    $this->assertEqual(
      array(
        // Not the namespace, and the function from the line of its name.
        array(4, 13, 'Foo::Bar(int a) {'),
        array(5, 7, '  if (a) {'),
        // Blocks starting on one line show it once, as long as the longer.
        array(7, 11, '  } else if (a > 1) {'),
        array(9, 11, '  } else {'),
      ),
      $headers['new']);
  }

  public function testOnlyKnownLinesWithoutTheWholeFile() {
    $analysis = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'scopes' => array(
        $this->newScope('block', null, 11, 13),
        $this->newScope('block', null, 14, 40),
      ),
    ));

    // Lines 10 to 20 of a longer file.
    $lines = array();
    for ($ii = 10; $ii <= 20; $ii++) {
      $lines[] = ' line '.$ii;
    }
    $text = CodeNavChangesetText::newFromHunks(
      array(CodeNavChangesetTextTestCase::newHunk(10, 10, $lines)));

    $headers = CodeNavBlockHeaders::newFromAnalyses(
      array('old' => $analysis, 'new' => $analysis),
      $text);
    $this->assertEqual(array(array(11, 13, 'line 11')), $headers['new']);
    $this->assertEqual($headers['new'], $headers['old']);
  }
}
