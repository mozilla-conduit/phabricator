<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * What a code navigation popover is about: an identifier clicked in a
 * changeset of a revision.
 */
final class CodeNavContext extends Phobject {

  private $viewer;
  private $revision;
  private $repository;
  private $changeset;
  private $name;
  private $textBefore = '';
  private $textAfter = '';
  private $side;
  private $line;
  private $col;

  // Loaded on first use; false means "not loaded yet".
  private $fileAnalysis = false;
  private $occurrence = false;
  private $stackResolver;

  public function setViewer(PhabricatorUser $viewer) {
    $this->viewer = $viewer;
    return $this;
  }

  public function getViewer() {
    return $this->viewer;
  }

  /**
   * @param DifferentialRevision $revision Loaded with needDiffIDs(true).
   */
  public function setRevision(DifferentialRevision $revision) {
    $this->revision = $revision;
    return $this;
  }

  public function getRevision() {
    return $this->revision;
  }

  public function setRepository(?PhabricatorRepository $repository) {
    $this->repository = $repository;
    return $this;
  }

  /**
   * @return PhabricatorRepository|null
   */
  public function getRepository() {
    return $this->repository;
  }

  public function setChangeset(DifferentialChangeset $changeset) {
    $this->changeset = $changeset;
    return $this;
  }

  /**
   * @return DifferentialChangeset|null Null when the context only describes
   *   a revision, to decide whether code navigation is offered at all.
   */
  public function getChangeset() {
    return $this->changeset;
  }

  public function setName($name) {
    $this->name = $name;
    return $this;
  }

  /**
   * @return string|null The clicked identifier, or null when the context only
   *   describes a revision.
   */
  public function getName() {
    return $this->name;
  }

  /**
   * Set the text around the identifier on its line, e.g. "  " and "* e;"
   * for "  Element* e;", which hints at what it refers to.
   */
  public function setSurroundingText($before, $after) {
    $this->textBefore = (string)$before;
    $this->textAfter = (string)$after;
    return $this;
  }

  public function getTextBefore() {
    return $this->textBefore;
  }

  public function getTextAfter() {
    return $this->textAfter;
  }

  /**
   * Set where the identifier is. Values that don't make sense are dropped.
   *
   * @param string|null $side "old" or "new".
   * @param int|null $line Line number on that side, from 1.
   * @param int|null $col Offset of the identifier in its line, in UTF-16
   *   code units as the browser counts them, from 0.
   */
  public function setPosition($side, $line, $col) {
    if (($side !== 'old' && $side !== 'new') ||
        !is_int($line) || $line < 1) {
      $side = null;
      $line = null;
      $col = null;
    }
    if (!is_int($col) || $col < 0) {
      $col = null;
    }

    $this->side = $side;
    $this->line = $line;
    $this->col = $col;
    return $this;
  }

  /**
   * @return string|null "old" or "new", or null if unknown.
   */
  public function getSide() {
    return $this->side;
  }

  /**
   * @return int|null Line number on @{method:getSide}'s side.
   */
  public function getLine() {
    return $this->line;
  }

  /**
   * @return int|null Offset of the identifier in its line.
   */
  public function getColumn() {
    return $this->col;
  }

  /**
   * Whether diffs of this revision's repository are analyzed, so stack and
   * file information can exist.
   */
  public function isAnalysisEnabled() {
    return CodeNavAnalyzeDiffWorker::isEnabledForRepository(
      $this->getRepository());
  }

  /**
   * The stored analysis of the side of the changeset the identifier is on.
   *
   * @return CodeNavFileAnalysis|null Null if there is none (yet), or the
   *   position is unknown.
   */
  public function getFileAnalysis() {
    if ($this->fileAnalysis === false) {
      $this->fileAnalysis = null;
      if ($this->changeset && $this->side !== null &&
          $this->isAnalysisEnabled()) {
        $diff_id = $this->changeset->getDiffID();
        $this->fileAnalysis = CodeNavAnalysisStorage::loadFileAnalysis(
          $diff_id,
          $this->changeset->getID(),
          $this->side);
        // E.g. an older diff of the revision whose analysis expired.
        if (!$this->fileAnalysis) {
          CodeNavAnalyzeDiffWorker::queueIfMissing($diff_id);
        }
      }
    }
    return $this->fileAnalysis;
  }

  /**
   * What the analyzer found at the clicked position: the occurrence of the
   * name there, with its role and the symbols it may refer to.
   *
   * @return dict|null See @{method:CodeNavFileAnalysis::getOccurrences}.
   */
  public function getOccurrence() {
    if ($this->occurrence === false) {
      $this->occurrence = null;
      $analysis = $this->getFileAnalysis();
      if ($analysis && $this->line !== null && $this->name !== null) {
        $this->occurrence = $analysis->findOccurrence(
          $this->line,
          $this->col,
          $this->name);
      }
    }
    return $this->occurrence;
  }

  /**
   * @return CodeNavStackResolver
   */
  public function getStackResolver() {
    if (!$this->stackResolver) {
      $this->stackResolver = CodeNavStack::newResolver(
        $this->viewer,
        $this->revision,
        $this->changeset->getDiff());
    }
    return $this->stackResolver;
  }

  /**
   * Load a revision's repository. Code navigation always uses the
   * revision's repository, never that of one of its diffs, so every part of
   * the feature agrees on it.
   *
   * @return PhabricatorRepository|null
   */
  public static function loadRepository(
    PhabricatorUser $viewer,
    DifferentialRevision $revision
  ) {
    $phid = $revision->getRepositoryPHID();
    if (!$phid) {
      return null;
    }

    return id(new PhabricatorRepositoryQuery())
      ->setViewer($viewer)
      ->withPHIDs(array($phid))
      ->executeOne();
  }

  /**
   * Whether a string looks like an identifier. Anything else, e.g. text a
   * syntax highlighter tagged as a name by mistake, is never looked up.
   */
  public static function isValidName($name) {
    return is_string($name) &&
      (bool)preg_match('/^[A-Za-z_$][A-Za-z0-9_$]{0,199}\z/', $name);
  }
}
