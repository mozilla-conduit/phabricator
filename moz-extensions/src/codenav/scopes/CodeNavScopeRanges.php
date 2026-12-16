<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * The functions and classes a changeset changes, by the lines they span on
 * each side, for links that show all of one where the diff view hides part
 * of it (see `behavior-codenav-reveal.js`). Those that aren't changed are
 * left out: the lines next to hidden ones may be in a function that only
 * happens to be next to a change, e.g. to a function the diff removes.
 */
final class CodeNavScopeRanges extends Phobject {

  private static $kinds = array('function', 'class');

  /**
   * @param map<string, CodeNavFileAnalysis> $sides Analyses by side.
   * @param CodeNavChangesetText $text The changeset's text, from its hunks.
   * @return map<string, list<list<wild>>> By side, sorted ranges as
   *   [line, endLine, kind, label].
   */
  public static function newFromAnalyses(
    array $sides,
    CodeNavChangesetText $text
  ) {
    $all = array();
    foreach (array('old', 'new') as $side) {
      $analysis = idx($sides, $side);
      if (!$analysis) {
        continue;
      }

      // Where the hunks don't have the whole file, the analyzer may have
      // seen gaps, so only ranges of lines the hunks have are trusted.
      // The view can only show lines the hunks have anyway.
      $known = null;
      if (!$text->getIsComplete()) {
        $known = ($side === 'old') ?
          $text->getOldLines() :
          $text->getNewLines();
      }

      $changed_lines = array_keys(
        ($side === 'old') ?
          $text->getRemovedLines() :
          $text->getAddedLines());
      sort($changed_lines);

      $ranges = array();
      foreach ($analysis->getScopes() as $scope) {
        $kind = $scope['kind'];
        $line = $scope['line'];
        $end_line = $scope['endLine'];
        if (!in_array($kind, self::$kinds, true) ||
            $scope['key'] === null ||
            $end_line <= $line) {
          continue;
        }
        if ($known !== null &&
            !self::isKnown($known, $line, $end_line)) {
          continue;
        }
        $ranges[] = array(
          'line' => $line,
          'endLine' => $end_line,
          'kind' => $kind,
          'key' => $scope['key'],
          'isChanged' => self::hasLineIn($changed_lines, $line, $end_line),
        );
      }
      $all[$side] = $ranges;
    }

    // Lines only removed from a function change it on the new side too,
    // and lines only added on the old side. A function is the same on
    // both sides if it has the same name and, for overloads, which share
    // their name, comes in the same place among them, as long as both
    // sides have as many.
    $counts = array();
    foreach ($all as $side => $ranges) {
      foreach ($ranges as $index => $range) {
        $name = $range['kind'].' '.$range['key'];
        $ordinal = (int)idx(idx($counts, $side, array()), $name, 0);
        $counts[$side][$name] = $ordinal + 1;
        $all[$side][$index]['name'] = $name;
        $all[$side][$index]['ordinal'] = $ordinal;
      }
    }
    $changed = array();
    foreach ($all as $side => $ranges) {
      foreach ($ranges as $range) {
        if ($range['isChanged']) {
          $changed[$range['name'].' '.$range['ordinal']] = true;
        }
      }
    }

    $out = array();
    foreach ($all as $side => $ranges) {
      $other = ($side === 'old') ? 'new' : 'old';
      $kept = array();
      foreach ($ranges as $range) {
        $name = $range['name'];
        $is_paired = isset($all[$other]) &&
          (idx(idx($counts, $other, array()), $name) === $counts[$side][$name]);
        if (!$range['isChanged'] &&
            !($is_paired && isset($changed[$name.' '.$range['ordinal']]))) {
          continue;
        }
        $kept[] = array(
          $range['line'],
          $range['endLine'],
          $range['kind'],
          self::getLabel($range['kind'], $range['key']),
        );
      }
      usort($kept, function ($a, $b) {
        if ($a[0] !== $b[0]) {
          return $a[0] - $b[0];
        }
        return $b[1] - $a[1];
      });
      $out[$side] = $kept;
    }
    return $out;
  }

  /**
   * @param list<int> $lines Sorted line numbers.
   */
  private static function hasLineIn(array $lines, $line, $end_line) {
    // The first line at or after the start of the range, found by binary
    // search, as a file can have thousands of scopes and changed lines.
    $lo = 0;
    $hi = count($lines);
    while ($lo < $hi) {
      $mid = ($lo + $hi) >> 1;
      if ($lines[$mid] < $line) {
        $lo = $mid + 1;
      } else {
        $hi = $mid;
      }
    }
    return ($lo < count($lines)) && ($lines[$lo] <= $end_line);
  }

  private static function isKnown(array $known, $line, $end_line) {
    for ($ii = $line; $ii <= $end_line; $ii++) {
      if (!isset($known[$ii])) {
        return false;
      }
    }
    return true;
  }

  private static function getLabel($kind, $key) {
    if ($kind === 'function') {
      return pht(
        'Show %s',
        CodeNavFileAnalysis::getFunctionDisplayName($key));
    }
    return pht(
      'Show Class %s',
      CodeNavFileAnalysis::getDisplayName($key));
  }
}
