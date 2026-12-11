<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * The old and new file of a changeset, as far as its hunks show them.
 *
 * moz-phab uploads git diffs with the whole file as context, so usually the
 * hunks show both files completely. When they don't, the missing lines are
 * unknown: they are rendered as blank lines so line numbers stay right, or
 * filled in from the file at the diff's base commit when it is available.
 */
final class CodeNavChangesetText extends Phobject {

  // Don't render absurdly long files, e.g. from a hunk at a huge offset.
  const MAX_FILE_LINES = 200000;

  private $oldLines = array();
  private $newLines = array();
  private $addedLines = array();
  private $removedLines = array();
  private $isComplete = false;
  // Whether the hunks certainly show the whole files, rather than probably.
  private $isCertain = false;
  private $hunkRanges = array();

  /**
   * @param list<DifferentialHunk> $hunks
   * @param int|null $change_type The changeset's
   *   @{class:DifferentialChangeType}, or null if unknown.
   */
  public static function newFromHunks(array $hunks, $change_type = null) {
    assert_instances_of($hunks, 'DifferentialHunk');

    $text = new self();
    foreach ($hunks as $hunk) {
      $text->hunkRanges[] = array(
        (int)$hunk->getOldOffset(),
        (int)$hunk->getOldLen(),
      );
      foreach ($hunk->getStructuredOldFile() as $number => $line) {
        if ($line['type'] === '\\') {
          continue;
        }
        $text->oldLines[$number] = $line['text'];
        if ($line['type'] === '-') {
          $text->removedLines[$number] = true;
        }
      }
      foreach ($hunk->getStructuredNewFile() as $number => $line) {
        if ($line['type'] === '\\') {
          continue;
        }
        $text->newLines[$number] = $line['text'];
        if ($line['type'] === '+') {
          $text->addedLines[$number] = true;
        }
      }
    }

    $text->isCertain = self::certainlyCoversWholeFiles($hunks, $change_type);
    $text->isComplete = $text->isCertain || self::coversWholeFiles($hunks);
    return $text;
  }

  /**
   * Whether the hunks probably show both files from their first line to
   * their last.
   *
   * A diff made with unlimited context has one hunk starting at the first
   * line of both files. Its end can't be checked without the old file, but
   * diffs with less context almost always start later or have several
   * hunks.
   */
  private static function coversWholeFiles(array $hunks) {
    if (count($hunks) !== 1) {
      return false;
    }
    $hunk = head($hunks);
    $old_ok = ((int)$hunk->getOldOffset() <= 1);
    $new_ok = ((int)$hunk->getNewOffset() <= 1);
    return $old_ok && $new_ok;
  }

  /**
   * Whether the hunks show both files for sure: there are none, or the file
   * is added or deleted, so one hunk has all of its lines.
   *
   * The hunk alone can't tell: an insertion without context before the
   * first line of an existing file is also "@@ -0,0 +1,n @@", and removing
   * its first lines is "@@ -1,n +0,0 @@".
   */
  private static function certainlyCoversWholeFiles(
    array $hunks,
    $change_type
  ) {
    if (!$hunks) {
      return true;
    }
    if (count($hunks) !== 1) {
      return false;
    }
    $hunk = head($hunks);
    switch ($change_type) {
      case DifferentialChangeType::TYPE_ADD:
        return !(int)$hunk->getOldLen();
      case DifferentialChangeType::TYPE_DELETE:
        return !(int)$hunk->getNewLen();
      default:
        return false;
    }
  }

  /**
   * Whether filling in the files from the diff's base would help: they are
   * incomplete, or may be.
   */
  public function shouldCompleteFromBase() {
    return !$this->isCertain;
  }

  /**
   * Fill in the lines the hunks don't show from the old file at the diff's
   * base. The new file is the old file with each hunk applied.
   *
   * @param string $base_text The whole old file.
   */
  public function completeFromBase($base_text) {
    $base = phutil_split_lines($base_text, false);
    $old = array();
    foreach ($base as $index => $line) {
      $old[$index + 1] = $line;
    }

    // The hunks must agree with the base, or it's the wrong base.
    foreach ($this->oldLines as $number => $line) {
      if (!isset($old[$number]) ||
          rtrim($old[$number], "\r\n") !== rtrim($line, "\r\n")) {
        return false;
      }
    }

    // Walk the base, replacing each hunk's old lines with its new lines.
    $new = array();
    $old_number = 1;
    $new_number = 1;
    $ranges = $this->hunkRanges;
    usort($ranges, function ($a, $b) {
      return $a[0] - $b[0];
    });
    foreach ($ranges as $range) {
      list($offset, $length) = $range;
      // A hunk that removes nothing, e.g. "@@ -2,0 +3 @@" from a diff
      // without context, comes after its line rather than at it.
      $first = $length ? $offset : $offset + 1;
      while ($old_number < $first && isset($old[$old_number])) {
        $new[$new_number++] = $old[$old_number++];
      }
      // The hunk's own new lines are already known by their numbers.
      $old_number = $first + $length;
      while (isset($this->newLines[$new_number])) {
        $new[$new_number] = $this->newLines[$new_number];
        $new_number++;
      }
    }
    while (isset($old[$old_number])) {
      $new[$new_number++] = $old[$old_number++];
    }

    $this->oldLines = $old;
    $this->newLines = $new;
    $this->isComplete = true;
    $this->isCertain = true;
    return true;
  }

  public function getIsComplete() {
    return $this->isComplete;
  }

  /**
   * @return map<int, string> Known lines of the old file by line number.
   */
  public function getOldLines() {
    return $this->oldLines;
  }

  /**
   * @return map<int, string> Known lines of the new file by line number.
   */
  public function getNewLines() {
    return $this->newLines;
  }

  /**
   * @return map<int, bool> Numbers of added lines in the new file as keys.
   */
  public function getAddedLines() {
    return $this->addedLines;
  }

  /**
   * @return map<int, bool> Numbers of removed lines in the old file as keys.
   */
  public function getRemovedLines() {
    return $this->removedLines;
  }

  public function renderOldFile() {
    return self::renderSparseFile($this->oldLines);
  }

  public function renderNewFile() {
    return self::renderSparseFile($this->newLines);
  }

  private static function renderSparseFile(array $lines) {
    if (!$lines) {
      return '';
    }

    $last = min(max(array_keys($lines)), self::MAX_FILE_LINES);
    $file = array();
    for ($number = 1; $number <= $last; $number++) {
      $text = idx($lines, $number, '');
      $file[] = rtrim($text, "\r\n")."\n";
    }

    return implode('', $file);
  }
}
