<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavChangesetTextTestCase extends PhabricatorTestCase {

  public static function newHunk($old_offset, $new_offset, array $lines) {
    $old_len = 0;
    $new_len = 0;
    foreach ($lines as $line) {
      if ($line[0] === '\\') {
        continue;
      }
      if ($line[0] !== '+') {
        $old_len++;
      }
      if ($line[0] !== '-') {
        $new_len++;
      }
    }

    return id(new DifferentialHunk())
      ->setOldOffset($old_offset)
      ->setOldLen($old_len)
      ->setNewOffset($new_offset)
      ->setNewLen($new_len)
      ->setChanges(implode("\n", $lines)."\n");
  }

  public function testSparseFiles() {
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(3, 3, array(
        ' a',
        '-b',
        '+B',
      )),
      self::newHunk(10, 10, array(
        ' x',
        '+y',
      )),
    ));

    $this->assertFalse($text->getIsComplete());
    $this->assertEqual(
      array(3 => "a\n", 4 => "b\n", 10 => "x\n"),
      $text->getOldLines());
    $this->assertEqual(
      array(3 => "a\n", 4 => "B\n", 10 => "x\n", 11 => "y\n"),
      $text->getNewLines());
    $this->assertEqual(array(4 => true, 11 => true), $text->getAddedLines());
    $this->assertEqual(array(4 => true), $text->getRemovedLines());

    $this->assertEqual(
      "\n\na\nB\n\n\n\n\n\nx\ny\n",
      $text->renderNewFile(),
      pht('Unknown lines are empty, so line numbers stay right.'));
  }

  public function testWholeFileContext() {
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(1, 1, array(
        ' a',
        '-b',
        '+B',
        ' c',
      )),
    ));
    $this->assertTrue($text->getIsComplete());
    $this->assertTrue(
      $text->shouldCompleteFromBase(),
      pht('The file may go on after the hunk.'));

    $added = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(0, 1, array('+a', '+b')),
    ), DifferentialChangeType::TYPE_ADD);
    $this->assertTrue($added->getIsComplete(), pht('An added file.'));
    $this->assertFalse($added->shouldCompleteFromBase());

    $deleted = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(1, 0, array('-a', '-b')),
    ), DifferentialChangeType::TYPE_DELETE);
    $this->assertFalse(
      $deleted->shouldCompleteFromBase(),
      pht('A deleted file.'));
  }

  public function testInsertionAtTheTopIsNotAnAddedFile() {
    // "git diff -U0" of an insertion before the first line of an existing
    // file looks like an added file: "@@ -0,0 +1,1 @@".
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(0, 1, array('+X')),
    ), DifferentialChangeType::TYPE_CHANGE);
    $this->assertTrue($text->shouldCompleteFromBase());
    $this->assertTrue($text->completeFromBase("a\nb\n"));
    $this->assertEqual("X\na\nb\n", $text->renderNewFile());

    // Likewise removing the first lines: "@@ -1,1 +0,0 @@".
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(1, 0, array('-a')),
    ), DifferentialChangeType::TYPE_CHANGE);
    $this->assertTrue($text->shouldCompleteFromBase());
    $this->assertTrue($text->completeFromBase("a\nb\n"));
    $this->assertEqual("b\n", $text->renderNewFile());
  }

  public function testHunkAtTheStartIsCompletedFromBase() {
    // Three lines of context around a change in the first lines of a
    // longer file.
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(1, 1, array(
        ' a',
        '-b',
        '+B',
        ' c',
      )),
    ));
    $this->assertTrue($text->completeFromBase("a\nb\nc\nd\ne\n"));
    $this->assertEqual("a\nB\nc\nd\ne\n", $text->renderNewFile());
    $this->assertFalse($text->shouldCompleteFromBase());
  }

  public function testInsertionWithoutContext() {
    // "git diff -U0": an insertion after line 2 removes nothing.
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(2, 3, array('+X')),
    ));
    $this->assertTrue($text->completeFromBase("a\nb\nc\n"));
    $this->assertEqual("a\nb\nX\nc\n", $text->renderNewFile());
    $this->assertEqual(array(3 => true), $text->getAddedLines());

    $first = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(0, 1, array('+X')),
      self::newHunk(2, 3, array('-b', '+Y')),
    ));
    $this->assertTrue($first->completeFromBase("a\nb\nc\n"));
    $this->assertEqual(
      "X\na\nY\nc\n",
      $first->renderNewFile(),
      pht('An insertion before the first line.'));
  }

  public function testCompleteFromBase() {
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(2, 2, array(
        ' b',
        '-c',
        '+C',
        '+C2',
      )),
      self::newHunk(5, 6, array(
        '-e',
      )),
    ));
    $this->assertFalse($text->getIsComplete());

    $this->assertTrue($text->completeFromBase("a\nb\nc\nd\ne\nf\n"));
    $this->assertTrue($text->getIsComplete());
    $this->assertEqual("a\nb\nc\nd\ne\nf\n", $text->renderOldFile());
    $this->assertEqual("a\nb\nC\nC2\nd\nf\n", $text->renderNewFile());

    $wrong = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(2, 2, array(' b', '-c', '+C')),
    ));
    $this->assertFalse(
      $wrong->completeFromBase("a\nX\nc\n"),
      pht('A base that disagrees with the hunks is not used.'));
    $this->assertFalse($wrong->getIsComplete());
  }

  public function testNoNewlineAtEndOfFile() {
    $text = CodeNavChangesetText::newFromHunks(array(
      self::newHunk(1, 1, array(
        '-x',
        '\\ No newline at end of file',
        '+x',
      )),
    ));

    $this->assertEqual(array(1 => 'x'), $text->getOldLines());
    $this->assertEqual(array(1 => "x\n"), $text->getNewLines());
  }
}
