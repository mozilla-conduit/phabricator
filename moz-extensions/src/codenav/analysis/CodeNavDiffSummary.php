<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * What one diff does to symbols, for relating it to the rest of its stack.
 *
 *   - Events: symbols the diff introduces, removes, or whose signature or
 *     body it changes, and functions it adds overloads of, by symbol key
 *     (e.g. "cpp:mozilla::dom::Foo::Init").
 *   - Uses: identifiers on added lines, with the keys they may refer to.
 *     Which key they refer to depends on the stack, so it is decided when
 *     the stack is known (see @{class:CodeNavStackResolver}).
 *   - Known keys: every symbol the diff's files define, so a use can be
 *     resolved to a symbol that exists rather than to a guess.
 */
final class CodeNavDiffSummary extends Phobject {

  // The format of everything stored about a diff, this summary and its
  // file analyses. Bump it when the analysis, the analyzer's output or the
  // stored form changes in a way that makes stored results wrong: results
  // in an older format are ignored, and "codenav-analyze" replaces them.
  // 4: scopes include statement blocks ("if", "for", ...), for the first
  // lines of the blocks around a line.
  const FORMAT = 4;

  const STATUS_OK = 'ok';
  const STATUS_PARTIAL = 'partial';
  const STATUS_SKIPPED = 'skipped';
  const STATUS_FAILED = 'failed';

  const EVENT_INTRODUCED = 'introduced';
  const EVENT_REMOVED = 'removed';
  const EVENT_SIGNATURE = 'signature';
  const EVENT_BODY = 'body';
  // Another overload of a function, which leaves the others as they are.
  const EVENT_OVERLOAD = 'overload';

  // Keep the summary small for names used all over a diff.
  const MAX_USES_PER_NAME = 50;

  private $status = self::STATUS_OK;
  private $reason;
  private $analyzerVersion;
  private $events = array();
  private $uses = array();
  private $known = array();
  private $files = array();

  public static function newWithStatus($status, $reason = null) {
    $summary = new self();
    $summary->status = $status;
    $summary->reason = $reason;
    return $summary;
  }

  /**
   * @return CodeNavDiffSummary|null Null for an older format.
   */
  public static function newFromDictionary(array $data) {
    if (idx($data, 'format') !== self::FORMAT) {
      return null;
    }
    $summary = new self();
    $summary->status = (string)idx($data, 'status');
    $summary->reason = idx($data, 'reason');
    $summary->analyzerVersion = idx($data, 'analyzer');
    $summary->events = idx($data, 'events', array());
    $summary->uses = idx($data, 'uses', array());
    $summary->known = array_fuse(idx($data, 'known', array()));
    $summary->files = idx($data, 'files', array());
    return $summary;
  }

  public function toDictionary() {
    return array(
      'format' => self::FORMAT,
      'status' => $this->status,
      'reason' => $this->reason,
      'analyzer' => $this->analyzerVersion,
      'events' => $this->events,
      'uses' => $this->uses,
      'known' => array_keys($this->known),
      'files' => $this->files,
    );
  }

  public function getStatus() {
    return $this->status;
  }

  public function setStatus($status, $reason = null) {
    $this->status = $status;
    $this->reason = $reason;
    return $this;
  }

  public function getReason() {
    return $this->reason;
  }

  public function setAnalyzerVersion($version) {
    $this->analyzerVersion = $version;
    return $this;
  }

  /**
   * @param dict $event With the keys "type", "key", "name", "kind",
   *   "changesetID", "path", "side", "line", "endLine" and, for signature
   *   changes, "oldSignature" and "newSignature", for added overloads
   *   "newSignature".
   */
  public function addEvent(array $event) {
    $this->events[] = $event;
    return $this;
  }

  /**
   * @return list<dict>
   */
  public function getEvents() {
    return $this->events;
  }

  /**
   * @param dict $use With the keys "changesetID", "path", "line", "col",
   *   "enclosing", "resolved" and "candidates".
   */
  public function addUse($name, array $use) {
    if (count(idx($this->uses, $name, array())) >= self::MAX_USES_PER_NAME) {
      return $this;
    }
    $this->uses[$name][] = $use;
    return $this;
  }

  /**
   * @return list<dict> Uses of a name on added lines.
   */
  public function getUses($name) {
    return idx($this->uses, $name, array());
  }

  public function addKnownKey($key) {
    $this->known[$key] = $key;
    return $this;
  }

  public function isKnownKey($key) {
    return isset($this->known[$key]);
  }

  public function getKnownKeys() {
    return $this->known;
  }

  /**
   * @param dict $info With the keys "path", "status" and optionally
   *   "reason".
   */
  public function setFileInfo($changeset_id, array $info) {
    $this->files[(string)$changeset_id] = $info;
    return $this;
  }

  public function getFileInfo($changeset_id) {
    return idx($this->files, (string)$changeset_id);
  }
}
