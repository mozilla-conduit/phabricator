<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * A line, or range of lines, on one side of a changeset of a diff of a
 * revision.
 */
final class CodeNavDiffTarget extends CodeNavTarget {

  private $revisionID;
  private $diffID;
  private $changesetID;
  private $side = 'new';
  private $line;
  private $endLine;
  private $isOnPage = false;

  public function setRevisionID($revision_id) {
    $this->revisionID = (int)$revision_id;
    return $this;
  }

  public function getRevisionID() {
    return $this->revisionID;
  }

  public function setDiffID($diff_id) {
    $this->diffID = (int)$diff_id;
    return $this;
  }

  public function getDiffID() {
    return $this->diffID;
  }

  public function setChangesetID($changeset_id) {
    $this->changesetID = (int)$changeset_id;
    return $this;
  }

  public function getChangesetID() {
    return $this->changesetID;
  }

  /**
   * @param string $side "old" or "new".
   */
  public function setSide($side) {
    $this->side = ($side === 'old') ? 'old' : 'new';
    return $this;
  }

  public function getSide() {
    return $this->side;
  }

  public function setLine($line) {
    $this->line = (int)$line;
    return $this;
  }

  public function getLine() {
    return $this->line;
  }

  /**
   * The last line of what the target points to, e.g. the end of a
   * function's body. Null if it is only the one line.
   */
  public function setEndLine($end_line) {
    $end_line = ($end_line === null) ? null : (int)$end_line;
    if ($end_line !== null && $end_line <= $this->line) {
      $end_line = null;
    }
    $this->endLine = $end_line;
    return $this;
  }

  public function getEndLine() {
    return $this->endLine;
  }

  /**
   * Mark the target as being in the diff the page shows, so links to it
   * jump there without loading the page again.
   */
  public function setIsOnPage($is_on_page) {
    $this->isOnPage = (bool)$is_on_page;
    return $this;
  }

  public function getURI() {
    // Differential gives line cells IDs like "C123NL45" (changeset 123, new
    // line 45).
    $anchor = sprintf(
      '#C%d%sL%d',
      $this->changesetID,
      ($this->side === 'old') ? 'O' : 'N',
      $this->line);

    if ($this->isOnPage) {
      return $anchor;
    }

    return sprintf('/D%d?id=%d', $this->revisionID, $this->diffID).$anchor;
  }

  public function toDictionary() {
    return array(
      'type' => 'diff',
      'revisionID' => $this->revisionID,
      'diffID' => $this->diffID,
      'changesetID' => $this->changesetID,
      'side' => $this->side,
      'line' => $this->line,
      'endLine' => $this->endLine,
    );
  }
}
