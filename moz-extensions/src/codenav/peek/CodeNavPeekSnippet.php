<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * The part of a diff a peek shows: the rows of a changeset's hunks around
 * what a target points to, cut to a size that fits in a popover.
 *
 * A row is a context line, a removed line or an added line, as in a
 * unified diff. A target names a line on one side of the diff.
 *
 * A target with an end line, e.g. a definition, shows from its first line
 * to its last, with the rows of the other side in between: e.g. the old
 * signature of a function whose signature changed. Removed or added rows
 * right before its first line and right after its last are included too,
 * since they are often what replaced it. A target without an end line,
 * e.g. a use, shows its row with a few rows around it.
 *
 * Either way, a few rows of context come before and after.
 *
 * A snippet can be grown by rows above and below, like "Show 20 Lines" in
 * the diff view grows a diff.
 *
 * Rows never cross hunks: what lies between two hunks is unknown. A
 * snippet says when that cut a definition short. moz-phab uploads diffs
 * with the whole file as context, so usually there is one hunk.
 */
final class CodeNavPeekSnippet extends Phobject {

  const MAX_ROWS = 40;
  const CONTEXT_ROWS = 4;
  // How many rows of the other side right before a definition are shown at
  // first, e.g. of a long function it replaced. More would push the
  // definition out of what fits.
  const MAX_LEADING_ROWS = 10;
  // How many rows a click on "Show more" adds.
  const MORE_ROWS = 20;
  // "Show all" is only offered up to this many rows: a peek isn't meant to
  // show a whole file.
  const MAX_ALL_ROWS = 500;

  const TYPE_CONTEXT = ' ';
  const TYPE_REMOVED = '-';
  const TYPE_ADDED = '+';

  private $rows = array();
  private $side;
  private $targetLine;
  private $above = 0;
  private $below = 0;
  private $moreAbove = 0;
  private $moreBelow = 0;
  private $hasGapAbove = false;
  private $hasGapBelow = false;
  private $isIncomplete = false;

  /**
   * Make rows from a changeset's hunks.
   *
   * @param list<DifferentialHunk> $hunks
   * @return list<dict> See @{method:newFromRows}.
   */
  public static function newRowsFromHunks(array $hunks) {
    assert_instances_of($hunks, 'DifferentialHunk');

    $specs = array();
    foreach ($hunks as $hunk) {
      $specs[] = array(
        'oldOffset' => (int)$hunk->getOldOffset(),
        'newOffset' => (int)$hunk->getNewOffset(),
        'lines' => $hunk->getSplitLines(),
      );
    }
    return self::newRowsFromHunkSpecs($specs);
  }

  /**
   * Make rows from hunks given as their offsets and lines, each line
   * starting with " ", "-", "+" or "\" like in a unified diff.
   *
   * @param list<dict> $specs With "oldOffset", "newOffset" and "lines".
   * @return list<dict> See @{method:newFromRows}.
   */
  public static function newRowsFromHunkSpecs(array $specs) {
    $rows = array();
    foreach ($specs as $index => $spec) {
      $old = (int)$spec['oldOffset'];
      $new = (int)$spec['newOffset'];
      foreach ($spec['lines'] as $line) {
        if (!strlen($line)) {
          continue;
        }
        $type = $line[0];
        $text = rtrim(substr($line, 1), "\r\n");
        switch ($type) {
          case self::TYPE_CONTEXT:
            $rows[] = self::newRow($index, $type, $old++, $new++, $text);
            break;
          case self::TYPE_REMOVED:
            $rows[] = self::newRow($index, $type, $old++, null, $text);
            break;
          case self::TYPE_ADDED:
            $rows[] = self::newRow($index, $type, null, $new++, $text);
            break;
          default:
            // E.g. "\ No newline at end of file".
            break;
        }
      }
    }
    return $rows;
  }

  private static function newRow($hunk, $type, $old, $new, $text) {
    return array(
      'hunk' => $hunk,
      'type' => $type,
      'old' => $old,
      'new' => $new,
      'text' => $text,
    );
  }

  /**
   * @param list<dict> $rows Rows of a changeset, in order, each with "hunk",
   *   "type", "old" and "new" (line numbers, or null on the side the row
   *   isn't on) and "text".
   * @param string $side "old" or "new": the side the target's lines are on.
   * @param int $line The target's line.
   * @param int|null $end_line The target's last line, if it has one.
   * @param int $above Rows to show above what the snippet shows at first.
   * @param int $below Rows to show below what the snippet shows at first.
   * @return CodeNavPeekSnippet|null Null if the target's line isn't in the
   *   rows.
   */
  public static function newFromRows(
    array $rows,
    $side,
    $line,
    $end_line,
    $above = 0,
    $below = 0
  ) {
    $rows = array_values($rows);

    $target = null;
    foreach ($rows as $index => $row) {
      if ($row[$side] === $line) {
        $target = $index;
        break;
      }
    }
    if ($target === null) {
      return null;
    }

    $hunk = $rows[$target]['hunk'];
    $in_hunk = function ($index) use ($rows, $hunk) {
      return isset($rows[$index]) && $rows[$index]['hunk'] === $hunk;
    };

    $snippet = new self();
    $snippet->side = $side;
    $snippet->targetLine = $line;

    $first = $target;
    $last = $target;
    if ($end_line !== null && $end_line > $line) {
      // Rows of the other side right before the first line.
      for ($ii = 0; $ii < self::MAX_LEADING_ROWS; $ii++) {
        if (!$in_hunk($first - 1) || $rows[$first - 1][$side] !== null) {
          break;
        }
        $first--;
      }
      // Up to the last line, and rows of the other side right after it.
      while ($in_hunk($last + 1)) {
        $next = $rows[$last + 1][$side];
        if ($next !== null && $next > $end_line) {
          break;
        }
        $last++;
      }
      $reached = null;
      for ($index = $last; $index >= $first; $index--) {
        if ($rows[$index][$side] !== null) {
          $reached = $rows[$index][$side];
          break;
        }
      }
      $snippet->isIncomplete = ($reached < $end_line);
    }

    for ($ii = 0; $ii < self::CONTEXT_ROWS && $in_hunk($first - 1); $ii++) {
      $first--;
    }
    for ($ii = 0; $ii < self::CONTEXT_ROWS && $in_hunk($last + 1); $ii++) {
      $last++;
    }

    // What a long definition has beyond what fits can be shown on request.
    $last = min($last, $first + self::MAX_ROWS - 1);

    $snippet->above = max(0, (int)$above);
    $snippet->below = max(0, (int)$below);
    for ($ii = 0; $ii < $snippet->above && $in_hunk($first - 1); $ii++) {
      $first--;
    }
    for ($ii = 0; $ii < $snippet->below && $in_hunk($last + 1); $ii++) {
      $last++;
    }

    while ($in_hunk($first - 1 - $snippet->moreAbove)) {
      $snippet->moreAbove++;
    }
    while ($in_hunk($last + 1 + $snippet->moreBelow)) {
      $snippet->moreBelow++;
    }

    // Past the ends of the hunk, the file may go on. The first hunk is
    // known to start the file if it starts at line 1 on both sides; the
    // end of the file is only known not to be reached if more hunks follow.
    $hunk_first = $first - $snippet->moreAbove;
    $snippet->hasGapAbove = ($rows[$hunk_first]['old'] > 1) ||
      ($rows[$hunk_first]['new'] > 1);
    $snippet->hasGapBelow = isset($rows[$last + 1 + $snippet->moreBelow]);

    $snippet->rows = array_slice($rows, $first, $last - $first + 1);

    return $snippet;
  }

  /**
   * @return list<dict> The rows shown, see @{method:newFromRows}.
   */
  public function getRows() {
    return $this->rows;
  }

  /**
   * @return string "old" or "new".
   */
  public function getSide() {
    return $this->side;
  }

  public function getTargetLine() {
    return $this->targetLine;
  }

  /**
   * Whether a row is the target's line.
   */
  public function isTargetRow(array $row) {
    return $row[$this->side] === $this->targetLine;
  }

  /**
   * The rows above and below asked for, see @{method:newFromRows}.
   */
  public function getAbove() {
    return $this->above;
  }

  public function getBelow() {
    return $this->below;
  }

  /**
   * How many rows of the hunk there are above what the snippet shows.
   */
  public function getMoreAbove() {
    return $this->moreAbove;
  }

  /**
   * How many rows of the hunk there are below what the snippet shows.
   */
  public function getMoreBelow() {
    return $this->moreBelow;
  }

  /**
   * Whether the file goes on above the hunk, in lines the diff doesn't
   * have.
   */
  public function getHasGapAbove() {
    return $this->hasGapAbove;
  }

  /**
   * Whether the file goes on below the hunk, in lines the diff doesn't
   * have.
   */
  public function getHasGapBelow() {
    return $this->hasGapBelow;
  }

  /**
   * Whether the target goes on past rows the diff doesn't show.
   */
  public function getIsIncomplete() {
    return $this->isIncomplete;
  }
}
