<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * What the analyzer reported about one side of a changeset, in a compact
 * form for storage.
 *
 * The analyzer's JSON repeats names, keys and candidate lists for every
 * occurrence and is about ten times the size of the source. Here, strings
 * are kept once in tables and occurrences are rows of numbers, sorted by
 * position so one can be found by binary search.
 */
final class CodeNavFileAnalysis extends Phobject {

  // Stored with each diff's summary, so both are replaced together.
  const FORMAT = CodeNavDiffSummary::FORMAT;

  // Columns of an occurrence row.
  const O_LINE = 0;
  const O_COL = 1;
  const O_LEN = 2;
  const O_NAME = 3;
  const O_ROLE = 4;
  const O_CALL = 5;
  const O_ENCLOSING = 6;
  const O_RESOLVED = 7;
  const O_CANDIDATES = 8;
  const O_DECL_LINE = 9;
  const O_KEY = 10;

  private static $roles = array(
    'declaration',
    'local',
    'type',
    'member',
    'qualified',
    'namespace',
    'macro',
    'other',
  );

  private $status = 'ok';
  private $strings = array();
  private $candidateLists = array();
  private $definitions = array();
  private $occurrences = array();
  private $scopes = array();

  // Built while encoding.
  private $stringIndex = array();
  private $candidateIndex = array();

  /**
   * @param dict $result One file's result from @{class:CodeNavAnalyzer}.
   */
  public static function newFromAnalyzerResult(array $result) {
    $file = new self();
    $file->status = (string)idx($result, 'status', 'error');

    foreach (idx($result, 'definitions', array()) as $def) {
      $file->definitions[] = array(
        $file->intern($def['key']),
        $file->intern($def['kind']),
        (int)$def['line'],
        (int)$def['col'],
        (int)$def['endLine'],
        $def['declaration'] ? 1 : 0,
        isset($def['signature']) ? $file->intern($def['signature']) : -1,
      );
    }

    $role_codes = array_flip(self::$roles);
    foreach (idx($result, 'occurrences', array()) as $occ) {
      // Nothing can be clicked at an empty occurrence.
      if ((int)$occ['len'] < 1 || !strlen((string)$occ['name'])) {
        continue;
      }
      $candidates = idx($occ, 'candidates', array());
      $file->occurrences[] = array(
        (int)$occ['line'],
        (int)$occ['col'],
        (int)$occ['len'],
        $file->intern($occ['name']),
        idx($role_codes, $occ['role'], $role_codes['other']),
        idx($occ, 'call') ? 1 : 0,
        $file->internOptional(idx($occ, 'enclosing')),
        $file->internOptional(idx($occ, 'resolved')),
        $candidates ? $file->internCandidates($candidates) : -1,
        (int)idx($occ, 'declLine', 0),
        $file->internOptional(idx($occ, 'key')),
      );
    }
    usort($file->occurrences, function ($a, $b) {
      if ($a[0] !== $b[0]) {
        return $a[0] - $b[0];
      }
      return $a[1] - $b[1];
    });

    foreach (idx($result, 'scopes', array()) as $scope) {
      $file->scopes[] = array(
        $file->intern($scope['kind']),
        $file->internOptional(idx($scope, 'key')),
        (int)$scope['line'],
        (int)$scope['endLine'],
      );
    }

    $file->stringIndex = array();
    $file->candidateIndex = array();
    return $file;
  }

  public static function newFromDictionary(array $data) {
    if (idx($data, 'format') !== self::FORMAT) {
      throw new Exception(pht('Unknown code navigation file format.'));
    }
    $file = new self();
    $file->status = (string)idx($data, 'status');
    $file->strings = idx($data, 'strings', array());
    $file->candidateLists = idx($data, 'candidates', array());
    $file->definitions = idx($data, 'definitions', array());
    $file->occurrences = idx($data, 'occurrences', array());
    $file->scopes = idx($data, 'scopes', array());
    return $file;
  }

  public function toDictionary() {
    return array(
      'format' => self::FORMAT,
      'status' => $this->status,
      'strings' => $this->strings,
      'candidates' => $this->candidateLists,
      'definitions' => $this->definitions,
      'occurrences' => $this->occurrences,
      'scopes' => $this->scopes,
    );
  }

  public function getStatus() {
    return $this->status;
  }

  private function intern($string) {
    $string = (string)$string;
    if (!isset($this->stringIndex[$string])) {
      $this->stringIndex[$string] = count($this->strings);
      $this->strings[] = $string;
    }
    return $this->stringIndex[$string];
  }

  private function internOptional($string) {
    return ($string === null) ? -1 : $this->intern($string);
  }

  private function internCandidates(array $candidates) {
    $indexes = array();
    foreach ($candidates as $candidate) {
      $indexes[] = $this->intern($candidate);
    }
    $signature = implode(',', $indexes);
    if (!isset($this->candidateIndex[$signature])) {
      $this->candidateIndex[$signature] = count($this->candidateLists);
      $this->candidateLists[] = $indexes;
    }
    return $this->candidateIndex[$signature];
  }

  private function getString($index) {
    return ($index >= 0) ? idx($this->strings, $index) : null;
  }

  /**
   * @return list<dict> Definitions with the keys "key", "kind", "line",
   *   "col", "endLine", "declaration" and "signature".
   */
  public function getDefinitions() {
    $out = array();
    foreach ($this->definitions as $row) {
      $out[] = array(
        'key' => $this->getString($row[0]),
        'kind' => $this->getString($row[1]),
        'line' => $row[2],
        'col' => $row[3],
        'endLine' => $row[4],
        'declaration' => (bool)$row[5],
        'signature' => $this->getString($row[6]),
      );
    }
    return $out;
  }

  /**
   * @return list<dict> Namespaces, classes, functions, lambdas and
   *   statement blocks (kind "block", e.g. an "if" or a loop), with the keys
   *   "kind", "key" (null for lambdas, anonymous namespaces and blocks),
   *   "line" and "endLine". Callers that want only some kinds filter them.
   */
  public function getScopes() {
    $out = array();
    foreach ($this->scopes as $row) {
      $out[] = array(
        'kind' => $this->getString($row[0]),
        'key' => $this->getString($row[1]),
        'line' => (int)$row[2],
        'endLine' => (int)$row[3],
      );
    }
    return $out;
  }

  /**
   * @return list<dict> Occurrences in position order, as returned by
   *   @{method:getOccurrence}.
   */
  public function getOccurrences() {
    $out = array();
    foreach ($this->occurrences as $row) {
      $out[] = $this->expandOccurrence($row);
    }
    return $out;
  }

  /**
   * The occurrences on one line, in column order.
   */
  public function getOccurrencesOnLine($line) {
    $out = array();
    $count = count($this->occurrences);
    for ($ii = $this->findFirstOnLine($line); $ii < $count; $ii++) {
      $row = $this->occurrences[$ii];
      if ($row[self::O_LINE] !== $line) {
        break;
      }
      $out[] = $this->expandOccurrence($row);
    }
    return $out;
  }

  // How far the browser's column may be from the analyzer's, e.g. because
  // the page renders some character differently.
  const COLUMN_TOLERANCE = 2;

  /**
   * The occurrence of a name at a position: the one at the column, or the
   * only one of the name on the line, or else the nearest one if it is
   * close. A name used twice on a line, e.g. "x" in "a.x = x", is never
   * taken for the other use.
   *
   * @param int|null $col Null if unknown.
   * @return dict|null
   */
  public function findOccurrence($line, $col, $name) {
    $matches = array();
    foreach ($this->getOccurrencesOnLine($line) as $occ) {
      if ($occ['name'] === $name) {
        $matches[] = $occ;
      }
    }
    if (count($matches) === 1) {
      return head($matches);
    }
    if ($col === null) {
      return null;
    }

    $best = null;
    $best_distance = null;
    foreach ($matches as $occ) {
      $distance = abs($occ['col'] - $col);
      if ($best === null || $distance < $best_distance) {
        $best = $occ;
        $best_distance = $distance;
      }
    }
    if ($best_distance > self::COLUMN_TOLERANCE) {
      return null;
    }
    return $best;
  }

  private function findFirstOnLine($line) {
    $low = 0;
    $high = count($this->occurrences);
    while ($low < $high) {
      $mid = ($low + $high) >> 1;
      if ($this->occurrences[$mid][self::O_LINE] < $line) {
        $low = $mid + 1;
      } else {
        $high = $mid;
      }
    }
    return $low;
  }

  private function expandOccurrence(array $row) {
    $candidates = array();
    if ($row[self::O_CANDIDATES] >= 0) {
      $list = idx($this->candidateLists, $row[self::O_CANDIDATES], array());
      foreach ($list as $index) {
        $candidates[] = $this->getString($index);
      }
    }
    return array(
      'line' => $row[self::O_LINE],
      'col' => $row[self::O_COL],
      'len' => $row[self::O_LEN],
      'name' => $this->getString($row[self::O_NAME]),
      'role' => idx(self::$roles, $row[self::O_ROLE], 'other'),
      'call' => (bool)$row[self::O_CALL],
      'enclosing' => $this->getString($row[self::O_ENCLOSING]),
      'resolved' => $this->getString($row[self::O_RESOLVED]),
      'candidates' => $candidates,
      'declLine' => $row[self::O_DECL_LINE] ? $row[self::O_DECL_LINE] : null,
      'key' => $this->getString($row[self::O_KEY]),
    );
  }

  /**
   * A short name for a symbol key, for people:
   * "cpp:mozilla::dom::Foo::Init" -> "Foo::Init".
   */
  public static function getDisplayName($key) {
    $name = preg_replace('/\A\w+:/', '', $key);
    $parts = explode('::', $name);
    return implode('::', array_slice($parts, -2));
  }

  /**
   * "cpp:mozilla::dom::Foo::Bar" -> "Foo::Bar()".
   */
  public static function getFunctionDisplayName($key) {
    return self::getDisplayName($key).'()';
  }
}
