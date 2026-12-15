<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * The first lines of the blocks of a changeset: classes, functions,
 * lambdas and statements like "if (a) {". The diff view keeps those around
 * the line at the top of the screen in sight while scrolling, like
 * Searchfox and editors do (see `behavior-codenav-reveal.js`).
 *
 * Namespaces are left out: they would take the first lines in most files
 * and say little.
 */
final class CodeNavBlockHeaders extends Phobject {

  // Headers longer than this are cut: they are one line on screen.
  const MAX_TEXT_LENGTH = 200;

  private static $kinds = array('class', 'function', 'lambda', 'block');

  /**
   * @param map<string, CodeNavFileAnalysis> $sides Analyses by side.
   * @param CodeNavChangesetText $text The changeset's text, from its hunks.
   * @return map<string, list<list<wild>>> By side, headers as
   *   [line, endLine, text], sorted by line. A header is shown for the
   *   lines after its own, up to "endLine".
   */
  public static function newFromAnalyses(
    array $sides,
    CodeNavChangesetText $text
  ) {
    $out = array();
    foreach (array('old', 'new') as $side) {
      $analysis = idx($sides, $side);
      if (!$analysis) {
        continue;
      }
      $lines = ($side === 'old') ? $text->getOldLines() : $text->getNewLines();
      $is_complete = $text->getIsComplete();

      // A function's scope starts with its return type, which Gecko often
      // writes on a line of its own ("NS_IMETHODIMP"): its header is the
      // line with its name.
      $name_lines = array();
      foreach ($analysis->getDefinitions() as $def) {
        if (!$def['declaration']) {
          $name_lines[$def['key']][] = $def['line'];
        }
      }

      $by_line = array();
      foreach ($analysis->getScopes() as $scope) {
        if (!in_array($scope['kind'], self::$kinds, true)) {
          continue;
        }
        $line = $scope['line'];
        $end_line = $scope['endLine'];
        if ($scope['kind'] === 'function' && $scope['key'] !== null) {
          foreach (idx($name_lines, $scope['key'], array()) as $name_line) {
            if ($name_line >= $line && $name_line <= $end_line) {
              $line = $name_line;
              break;
            }
          }
        }
        if ($end_line <= $line || !isset($lines[$line])) {
          continue;
        }
        // Where the hunks don't have the whole file, the analyzer saw gaps:
        // only blocks whose lines the hunks all have are trusted.
        if (!$is_complete && !self::isKnown($lines, $line, $end_line)) {
          continue;
        }

        // Blocks starting on one line, e.g. "} catch (...) { try {", show
        // that line once, for as long as the longer one.
        if (isset($by_line[$line]) && $by_line[$line][1] >= $end_line) {
          continue;
        }
        $by_line[$line] = array(
          $line,
          $end_line,
          self::getText($lines[$line]),
        );
      }

      ksort($by_line);
      $out[$side] = array_values($by_line);
    }
    return $out;
  }

  private static function getText($line) {
    $text = rtrim(str_replace("\t", '  ', $line));
    if (strlen($text) > self::MAX_TEXT_LENGTH) {
      $text = id(new PhutilUTF8StringTruncator())
        ->setMaximumBytes(self::MAX_TEXT_LENGTH)
        ->truncateString($text);
    }
    return $text;
  }

  private static function isKnown(array $lines, $line, $end_line) {
    for ($ii = $line; $ii <= $end_line; $ii++) {
      if (!isset($lines[$ii])) {
        return false;
      }
    }
    return true;
  }
}
