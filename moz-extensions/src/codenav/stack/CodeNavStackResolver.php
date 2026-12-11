<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Relates identifiers in one revision ("this revision") to what its stack
 * does to symbols, by symbol key.
 *
 * Parts are ordered by depth: this revision has depth 0, the revisions it
 * depends on negative depths (-1 for its parent), and the revisions stacked
 * on it positive ones. A use in this revision sees the stack up to depth 0:
 * if the last event for its symbol there is a removal, it uses something
 * that no longer exists.
 *
 * An identifier refers to a key when the analyzer resolved it within its
 * file, or when it is the first of its candidates that some diff in the
 * stack defines ("likely"). Otherwise a stack symbol with the same name is
 * only shown as "possibly" related.
 */
final class CodeNavStackResolver extends Phobject {

  const CERTAIN = 'certain';
  const LIKELY = 'likely';
  const POSSIBLY = 'possibly';

  const MARK_DEFINED = 'defined';
  const MARK_CHANGED = 'changed';
  const MARK_SIGNATURE = 'signature';
  const MARK_REMOVED = 'removed';

  private $parts;
  private $known = array();
  private $eventsByKey = array();
  private $keysByName = array();

  /**
   * @param list<dict> $parts With the keys "revisionID", "monogram",
   *   "title", "diffID", "depth" and "summary" (a @{class:CodeNavDiffSummary}
   *   or null if the diff has no analysis yet). Exactly one part has depth 0.
   */
  public function __construct(array $parts) {
    usort($parts, function ($a, $b) {
      if ($a['depth'] !== $b['depth']) {
        return $a['depth'] - $b['depth'];
      }
      return $a['revisionID'] - $b['revisionID'];
    });
    $this->parts = $parts;

    foreach ($parts as $index => $part) {
      $summary = $part['summary'];
      if (!$summary) {
        continue;
      }
      $this->known += $summary->getKnownKeys();
      foreach ($summary->getEvents() as $event) {
        $this->eventsByKey[$event['key']][] = array(
          'type' => $event['type'],
          'part' => $index,
          'event' => $event,
        );
        $this->keysByName[$event['name']][$event['key']] = true;
      }
    }
  }

  public function getParts() {
    return $this->parts;
  }

  public function getSelf() {
    foreach ($this->parts as $part) {
      if ($part['depth'] === 0) {
        return $part;
      }
    }
    throw new Exception(pht('The stack has no part at depth 0.'));
  }

  /**
   * Parts whose diff has no analysis yet.
   */
  public function getPendingParts() {
    $pending = array();
    foreach ($this->parts as $part) {
      if (!$part['summary']) {
        $pending[] = $part;
      }
    }
    return $pending;
  }

  /**
   * The symbol an identifier refers to, as far as the stack can tell.
   *
   * @param string|null $resolved The key the analyzer resolved it to.
   * @param list<string> $candidates Keys it may refer to, in lookup order.
   * @return pair<string|null, string|null> The key and how sure that is.
   */
  public function resolve($resolved, array $candidates) {
    if ($resolved !== null) {
      return array($resolved, self::CERTAIN);
    }
    foreach ($candidates as $candidate) {
      if (isset($this->known[$candidate])) {
        return array($candidate, self::LIKELY);
      }
    }
    return array(null, null);
  }

  /**
   * Keys with events in the stack that have a name, for identifiers that
   * couldn't be resolved.
   *
   * @param list<string>|null $kinds Only keys of these kinds, e.g. "field"
   *   and "method", or null for any.
   * @return list<string>
   */
  public function getKeysNamed($name, ?array $kinds = null) {
    $keys = array();
    foreach (idx($this->keysByName, $name, array()) as $key => $ignored) {
      if ($kinds !== null) {
        $event = head($this->eventsByKey[$key]);
        if (!in_array($event['event']['kind'], $kinds, true)) {
          continue;
        }
      }
      $keys[] = $key;
    }
    return $keys;
  }

  public function hasEvents($key) {
    return isset($this->eventsByKey[$key]);
  }

  /**
   * Describe what the stack does to a symbol.
   *
   * @return dict|null Null if the stack does nothing to it. Otherwise:
   *   "events", in stack order, each with "type", "part" and "event";
   *   "uses", the uses in this revision and the ones above it, each with
   *   "part", "enclosing" and "locations"; and "removedBy", the part whose
   *   removal this revision's uses come after, or null.
   */
  public function describe($key) {
    $events = idx($this->eventsByKey, $key);
    if (!$events) {
      return null;
    }

    $name = $events[0]['event']['name'];
    $uses = array();
    foreach ($this->parts as $part) {
      if ($part['depth'] < 0 || !$part['summary']) {
        continue;
      }
      $groups = array();
      foreach ($part['summary']->getUses($name) as $use) {
        list($use_key) = $this->resolve($use['resolved'], $use['candidates']);
        if ($use_key !== $key) {
          continue;
        }
        $enclosing = $use['enclosing'];
        $groups[(string)$enclosing][] = $use;
      }
      foreach ($groups as $enclosing => $locations) {
        $uses[] = array(
          'part' => $part,
          'enclosing' => strlen($enclosing) ? $enclosing : null,
          'locations' => $locations,
        );
      }
    }

    $removed_by = null;
    $latest = $this->getLatestEventUpToSelf($key);
    if ($latest && $latest['type'] === CodeNavDiffSummary::EVENT_REMOVED) {
      foreach ($uses as $use) {
        if ($use['part']['depth'] === 0) {
          $removed_by = $this->parts[$latest['part']];
          break;
        }
      }
    }

    $out = array();
    foreach ($events as $event) {
      $out[] = array(
        'type' => $event['type'],
        'part' => $this->parts[$event['part']],
        'event' => $event['event'],
      );
    }

    return array(
      'events' => $out,
      'uses' => $uses,
      'removedBy' => $removed_by,
    );
  }

  /**
   * The last event for a key at this revision or below. Added overloads
   * don't count: they say nothing about the overloads a use may call.
   */
  public function getLatestEventUpToSelf($key) {
    $latest = null;
    foreach (idx($this->eventsByKey, $key, array()) as $event) {
      if ($this->parts[$event['part']]['depth'] > 0) {
        continue;
      }
      if ($event['type'] === CodeNavDiffSummary::EVENT_OVERLOAD) {
        continue;
      }
      // Within one part, keep the order the events were recorded in: a
      // part that removes and introduces a key leaves it defined.
      if ($latest === null ||
          $this->parts[$event['part']]['depth'] >=
            $this->parts[$latest['part']]['depth']) {
        $latest = $event;
      }
    }
    return $latest;
  }

  /**
   * Marks for the identifiers of one changeset of this revision.
   *
   * @param map<string, CodeNavFileAnalysis> $sides
   * @param map<int, bool> $added_lines Added lines of the new side.
   * @return list<list<wild>> Rows of side, line, column, length, mark.
   */
  public function getMarks(array $sides, array $added_lines) {
    $marks = array();
    foreach ($sides as $side => $analysis) {
      foreach ($analysis->getOccurrences() as $occ) {
        if (in_array($occ['role'], array('local', 'namespace'), true)) {
          continue;
        }
        $key = $occ['key'];
        if ($key === null) {
          list($key) = $this->resolve($occ['resolved'], $occ['candidates']);
        }
        if ($key === null || !$this->hasEvents($key)) {
          continue;
        }
        $mark = $this->getMark($key, $side, $occ, $added_lines);
        if ($mark !== null) {
          $marks[] = array(
            $side,
            $occ['line'],
            $occ['col'],
            $occ['len'],
            $mark,
          );
        }
      }
    }
    return $marks;
  }

  private function getMark($key, $side, array $occ, array $added_lines) {
    if ($side === 'old') {
      // On the old side, show what this revision removes or changes.
      foreach (idx($this->eventsByKey, $key, array()) as $event) {
        if ($this->parts[$event['part']]['depth'] !== 0) {
          continue;
        }
        if ($event['type'] === CodeNavDiffSummary::EVENT_REMOVED) {
          return self::MARK_REMOVED;
        }
      }
      return null;
    }

    $latest = $this->getLatestEventUpToSelf($key);
    if (!$latest) {
      return null;
    }
    switch ($latest['type']) {
      case CodeNavDiffSummary::EVENT_REMOVED:
        return self::MARK_REMOVED;
      case CodeNavDiffSummary::EVENT_SIGNATURE:
        // A call this revision didn't touch may still pass the old
        // arguments. Calls on added lines were written for the new ones.
        $is_self = ($this->parts[$latest['part']]['depth'] === 0);
        if ($occ['call'] && $occ['role'] !== 'declaration' &&
            !($is_self && isset($added_lines[$occ['line']]))) {
          return self::MARK_SIGNATURE;
        }
        return self::MARK_CHANGED;
      case CodeNavDiffSummary::EVENT_BODY:
        return self::MARK_CHANGED;
      default:
        return self::MARK_DEFINED;
    }
  }
}
