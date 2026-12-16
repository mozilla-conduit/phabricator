<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Read-only field holding whether a revision's active diff merges cleanly into
 * its target branch. The value is computed by `RevisionMergeConflictWorker` and
 * written directly to storage (never via a transaction), then exposed in the
 * revision "Details" section and over Conduit so Lando can surface its own
 * warning.
 */
final class DifferentialMergeConflictStatusField
  extends DifferentialStoredCustomField {

  const STATUS_CLEAN = 'clean';
  const STATUS_CONFLICT = 'conflict';
  const STATUS_UNKNOWN = 'unknown';

  // Keys used in the stored JSON payload.
  const KEY_STATUS = 'status';
  const KEY_REASON = 'reason';
  const KEY_REASON_CODE = 'reasonCode';
  const KEY_BASE_DIFF_CREATION_METHOD = 'baseDiffCreationMethod';
  const KEY_BASE_DIFF_SOURCE_CONTROL_SYSTEM = 'baseDiffSourceControlSystem';
  const KEY_TARGET_COMMIT = 'checkedAgainstCommit';
  const KEY_BASE_COMMIT = 'checkedAgainstBaseCommit';
  const KEY_BASE_REVISION_PHID = 'checkedAgainstBaseRevisionPHID';
  const KEY_DIFF_PHID = 'checkedAgainstDiffPHID';
  const KEY_DIFF_ID = 'checkedAgainstDiffID';
  const KEY_STACK_DIFF_PHIDS = 'checkedAgainstStackDiffPHIDs';
  const KEY_EPOCH = 'epoch';

  // Derived for the Conduit payload only; never written to storage.
  const KEY_IS_STALE = 'isStale';
  const KEY_HINT = 'hint';

/* -(  Core Properties and Field Identity  )--------------------------------- */

  public function getFieldKey() {
    return 'differential:merge-conflict-status';
  }

  public function getFieldKeyForConduit() {
    return 'merge.conflict.status';
  }

  public function getFieldName() {
    return pht('Merge Conflict Status');
  }

  public function getFieldDescription() {
    return pht(
      'Indicates whether the active diff merges cleanly into the target '.
      'branch.');
  }

  public function isFieldEnabled() {
    // Turning the feature off hides the field everywhere rather than leaving a
    // status behind that nothing will update.
    return (bool)PhabricatorEnv::getEnvConfig(
      MergeConflictConfigOptions::OPTION_ENABLED);
  }

  public function canDisableField() {
    // The field is managed automatically, so don't allow it to be switched off.
    return false;
  }

/* -(  Read-only: not user-editable  )--------------------------------------- */

  public function isFieldEditable() {
    return false;
  }

  public function shouldAppearInApplicationTransactions() {
    return false;
  }

  public function shouldAppearInEditView() {
    return false;
  }

  public function renderEditControl(array $handles) {
    return null;
  }

  protected function newCommentAction() {
    return null;
  }

/* -(  Storage  )------------------------------------------------------------ */

  public function getValueForStorage() {
    return phutil_json_encode($this->getValue());
  }

  public function setValueFromStorage($value) {
    try {
      $this->setValue(phutil_json_decode($value));
    } catch (PhutilJSONParserException $ex) {
      $this->setValue(array());
    }
    return $this;
  }

  /**
   * Persist a computed status for a revision directly to field storage,
   * bypassing the transaction editor so routine rechecks don't generate feed
   * stories, mail, or Herald evaluation (which would also risk re-triggering
   * the recompute). Mirrors the upsert in
   * `PhabricatorCustomField::applyApplicationTransactionExternalEffects()`.
   */
  public function writeStatusForObject(
    string $object_phid,
    array $value): self {
    $table = $this->newStorageObject();
    $conn_w = $table->establishConnection('w');

    queryfx(
      $conn_w,
      'INSERT INTO %T (objectPHID, fieldIndex, fieldValue)
        VALUES (%s, %s, %s)
        ON DUPLICATE KEY UPDATE fieldValue = VALUES(fieldValue)',
      $table->getTableName(),
      $object_phid,
      $this->getFieldIndex(),
      phutil_json_encode($value));

    return $this;
  }

  /**
   * Builds the payload stored for one completed check.
   *
   * The field owns the shape of its own storage, so callers hand over the
   * engine's result plus the inputs it ran against rather than assembling keys
   * themselves. The epoch is passed in so the caller decides what "now" means.
   */
  public static function newStatusValue(
    array $result,
    DifferentialDiff $diff,
    ?array $stack_diff_phids,
    int $epoch): array {

    return array(
      self::KEY_STATUS => idx($result, 'status'),
      self::KEY_REASON => idx($result, 'reason'),
      self::KEY_REASON_CODE => idx($result, 'reasonCode'),
      self::KEY_BASE_DIFF_CREATION_METHOD => idx(
        $result,
        'baseDiffCreationMethod'),
      self::KEY_BASE_DIFF_SOURCE_CONTROL_SYSTEM => idx(
        $result,
        'baseDiffSourceControlSystem'),
      self::KEY_TARGET_COMMIT => idx($result, 'targetCommit'),
      self::KEY_BASE_COMMIT => idx($result, 'baseCommit'),
      self::KEY_BASE_REVISION_PHID => idx($result, 'baseRevisionPHID'),
      self::KEY_DIFF_PHID => $diff->getPHID(),
      // Cast so the payload carries a JSON number; `LiskDAO` hands the ID
      // back as a string.
      self::KEY_DIFF_ID => (int)$diff->getID(),
      self::KEY_STACK_DIFF_PHIDS => $stack_diff_phids,
      self::KEY_EPOCH => $epoch,
    );
  }

  /**
   * Reads the currently-stored status payload for a revision directly from
   * field storage, returning the decoded array or `null` if nothing is stored
   * (or the stored value can't be decoded). Used to decide whether a recompute
   * would be redundant.
   */
  public function readStoredValueForObject(string $object_phid): ?array {
    $table = $this->newStorageObject();

    $row = queryfx_one(
      $table->establishConnection('r'),
      'SELECT fieldValue FROM %T WHERE objectPHID = %s AND fieldIndex = %s',
      $table->getTableName(),
      $object_phid,
      $this->getFieldIndex());

    if (!$row) {
      return null;
    }

    try {
      $value = phutil_json_decode($row['fieldValue']);
    } catch (PhutilJSONParserException $ex) {
      return null;
    }

    // A value that decodes to something other than an array is as unusable as
    // one that does not decode at all.
    if (!is_array($value)) {
      return null;
    }

    return $value;
  }

/* -(  Revision Lists  )----------------------------------------------------- */

  /**
   * Returns a map from PHID to `true` for the given revisions that currently
   * have a merge conflict.
   */
  public static function loadConflictedRevisionPHIDs(array $revisions): array {
    assert_instances_of($revisions, 'DifferentialRevision');

    $candidates = array();
    foreach ($revisions as $revision) {
      if ($revision->isClosed()) {
        continue;
      }

      $repository = $revision->getRepository();
      if (!$repository) {
        continue;
      }

      if (!RevisionMergeConflictWorker::isEnabledForRepository($repository)) {
        continue;
      }

      $candidates[$revision->getPHID()] = $revision;
    }

    if (!$candidates) {
      return array();
    }

    $rows = id(new DifferentialCustomFieldStorage())->loadAllWhere(
      'objectPHID IN (%Ls) AND fieldIndex = %s',
      array_keys($candidates),
      id(new self())->getFieldIndex());

    $result = array();
    foreach ($rows as $row) {
      try {
        $value = phutil_json_decode($row->getFieldValue());
      } catch (PhutilJSONParserException $ex) {
        continue;
      }

      $revision = $candidates[$row->getObjectPHID()];
      $active_diff_phid = $revision->getActiveDiffPHID();
      if (self::isConflictForActiveDiff($value, $active_diff_phid)) {
        $result[$revision->getPHID()] = true;
      }
    }

    return $result;
  }

  /**
   * A verdict for an earlier diff shows as "Recomputing" on the revision, so it
   * does not count as a conflict here either.
   */
  public static function isConflictForActiveDiff(
    $value,
    ?string $active_diff_phid): bool {

    if (!is_array($value)) {
      return false;
    }

    if (idx($value, self::KEY_STATUS) !== self::STATUS_CONFLICT) {
      return false;
    }

    return !self::isCheckedDiffStale(
      idx($value, self::KEY_DIFF_PHID),
      $active_diff_phid);
  }

/* -(  Property View  )------------------------------------------------------ */

  public function shouldAppearInPropertyView() {
    return true;
  }

  public function renderPropertyViewValue(array $handles) {
    $value = $this->getValue();
    if (!is_array($value) || empty($value[self::KEY_STATUS])) {
      return null;
    }

    if (!$this->isEnabledForRevisionRepository()) {
      return null;
    }

    // A revision that will never land has no useful mergeability. Closing one
    // also attaches a new commit-derived diff, which would otherwise leave the
    // stored status looking permanently stale.
    if ($this->isRevisionClosed()) {
      return null;
    }

    $value = $this->newViewerSafeValue($value);

    require_celerity_resource('merge-conflict-status-css', 'moz-extensions');

    // What the verdict was computed from matters as much as the verdict: a
    // reader who can see the diff, the time and the base can decide for
    // themselves whether an inconvenient answer is still worth believing.
    $rows = array(
      $this->newVerdictRow($value),
      $this->newLastCheckedRow($value),
      $this->newHintRow($value),
    );

    return phutil_tag(
      'div',
      array(
        'class' => 'merge-conflict-status',
      ),
      array_filter($rows));
  }

  /**
   * Renders the verdict itself. Landing a revision lands every revision below
   * it in the stack, and the check merges that whole stack, so this is a
   * statement about the landing rather than about this revision's own patch.
   */
  private function newVerdictRow(array $value) {
    if ($this->isStatusStale($value)) {
      return $this->newStatusRow(
        PHUIStatusItemView::ICON_CLOCK,
        'blue',
        pht('Recomputing'),
        pht('Recomputing for the latest diff'),
        pht(
          'The last result was computed for an earlier diff, or for an '.
          'earlier version of a revision below this one, so it is not '.
          'shown.'));
    }

    // The reason names the revision responsible and how much of the stack was
    // applied first, which is the actionable part of every verdict.
    $reason = idx($value, self::KEY_REASON);

    switch ($value[self::KEY_STATUS]) {
      case self::STATUS_CLEAN:
        return $this->newStatusRow(
          PHUIStatusItemView::ICON_ACCEPT,
          'green',
          pht('Merges Cleanly'),
          pht('Landing merges cleanly into the target branch'),
          $reason);
      case self::STATUS_CONFLICT:
        return $this->newStatusRow(
          PHUIStatusItemView::ICON_REJECT,
          'red',
          pht('Merge Conflict'),
          pht(
            'Landing may fail: this does not merge cleanly into the '.
            'target branch'),
          $reason);
      case self::STATUS_UNKNOWN:
      default:
        return $this->newStatusRow(
          PHUIStatusItemView::ICON_QUESTION,
          'grey',
          pht('Unknown'),
          pht('Mergeability could not be determined'),
          $reason);
    }
  }

  /**
   * Renders what the reader can do about a verdict the check could not reach,
   * or `null` when there is nothing useful to say.
   */
  private function newHintRow(array $value) {
    $hint = self::newHintForValue($value, $this->isStatusStale($value));
    if ($hint === null) {
      return null;
    }

    return $this->newStatusRow(
      PHUIStatusItemView::ICON_INFO,
      'blue',
      null,
      pht('What to do'),
      $hint);
  }

  /**
   * Suggests what to do about a stored verdict, or `null` when it is stale.
   *
   * A stale verdict is about to be replaced, so advice about it would describe
   * something that no longer applies.
   */
  public static function newHintForValue(array $value, bool $is_stale): ?string {
    if ($is_stale) {
      return null;
    }

    return self::newHint(
      idx($value, self::KEY_REASON_CODE),
      idx($value, self::KEY_BASE_DIFF_CREATION_METHOD),
      idx($value, self::KEY_BASE_DIFF_SOURCE_CONTROL_SYSTEM));
  }

  /**
   * Suggests what to do about a cause the check named.
   *
   * Written about the revision rather than to its author: this renders for
   * everyone who reads the revision, so second person would address the wrong
   * reader. Returns `null` for a cause with no useful advice, including every
   * definitive verdict, which records no code at all.
   */
  public static function newHint(
    ?string $reason_code,
    ?string $creation_method,
    ?string $source_control_system): ?string {

    switch ($reason_code) {
      case RevisionMergeConflictReasonException::CODE_BASE_MISSING:
        return self::newBaseMissingHint(
          $creation_method,
          $source_control_system);

      case RevisionMergeConflictReasonException::CODE_BASE_NOT_ANCESTOR:
        return pht(
          'Rebasing onto the target branch and updating the revision gives '.
          'the check a base it can merge from.');

      case RevisionMergeConflictReasonException::CODE_PATCH_DOES_NOT_APPLY:
        return pht(
          'The stack no longer applies to the commit it records as its base. '.
          'Rebasing the stack and updating its revisions will fix this.');

      case RevisionMergeConflictReasonException::CODE_PARENT_LANDED:
        return pht(
          'Updating this revision on top of the current target branch drops '.
          'the landed parent from the stack.');

      case RevisionMergeConflictReasonException::CODE_PARENT_ABANDONED:
        return pht(
          'Removing the dependency on the abandoned revision, or reparenting '.
          'this revision onto an open one, lets the stack be checked.');

      case RevisionMergeConflictReasonException::CODE_PARENT_OTHER_REPOSITORY:
        return pht(
          'A stack has to land into a single repository. Removing the '.
          'cross-repository dependency lets the check run.');

      case RevisionMergeConflictReasonException::CODE_STACK_NOT_LINEAR:
        return pht(
          'Merge checks follow one parent at a time. Editing the revision so '.
          'it depends on a single parent lets the stack be checked.');

      case RevisionMergeConflictReasonException::CODE_PATCH_TOO_LARGE:
        return pht(
          'Splitting the change into smaller revisions brings the stack '.
          'under the size the check can handle.');

      case RevisionMergeConflictReasonException::CODE_COMMAND_FAILED:
      case RevisionMergeConflictReasonException::CODE_INTERNAL_ERROR:
        return pht(
          'This is a fault on the Phabricator side rather than a problem '.
          'with the revision. The details are in the daemon log.');

      default:
        return null;
    }
  }

  /**
   * Explains a base commit this repository does not have.
   *
   * The two causes need opposite advice, so they are worth telling apart: a
   * Mercurial node recorded against a Git repository can never resolve, while
   * a Git commit that has not been fetched yet can be checked once it arrives.
   * Its arrival does not requeue the check, so the advice is to update the
   * revision rather than to change tooling, which they already do correctly.
   */
  private static function newBaseMissingHint(
    ?string $creation_method,
    ?string $source_control_system): string {

    if (!self::isMercurialTooling($creation_method, $source_control_system)) {
      return pht(
        'The base commit is not in this repository yet. Updating the '.
        'revision re-runs the check once it is; otherwise the check only '.
        're-runs when a commit touching the same files lands.');
    }

    if (phutil_nonempty_string($creation_method)) {
      return pht(
        'This revision was submitted with "%s", which records a Mercurial '.
        'base commit that does not exist in this Git repository. Submitting '.
        'from a native Git checkout lets the check run.',
        $creation_method);
    }

    return pht(
      'This revision records a Mercurial base commit, which does not exist '.
      'in this Git repository. Submitting from a native Git checkout lets '.
      'the check run.');
  }

  /**
   * Whether the base was submitted by tooling that names commits in Mercurial
   * terms.
   *
   * The creation method has to be consulted as well as the diff's own source
   * control system: `moz-phab-hg` submits against a Git repository, declaring
   * itself Git, while still recording Mercurial nodes.
   */
  public static function isMercurialTooling(
    ?string $creation_method,
    ?string $source_control_system): bool {

    if ($source_control_system === 'hg') {
      return true;
    }

    if (!phutil_nonempty_string($creation_method)) {
      return false;
    }

    if (strpos($creation_method, 'cinnabar') !== false) {
      return true;
    }

    return (substr($creation_method, -3) === '-hg') ||
           (strpos($creation_method, '-hg-') !== false);
  }

  /**
   * Renders when the stored verdict was computed and what it was computed
   * from, or `null` if the payload records neither.
   */
  private function newLastCheckedRow(array $value) {
    $epoch = idx($value, self::KEY_EPOCH);

    $description = self::newCheckedAgainstDescription(
      idx($value, self::KEY_DIFF_ID),
      $this->newBaseCommitName($value));

    if (!$epoch && $description === null) {
      return null;
    }

    if ($epoch) {
      $target = pht(
        'Last checked %s',
        phabricator_datetime($epoch, $this->requireViewer()));
    } else {
      $target = pht('Last checked at an unrecorded time');
    }

    return $this->newStatusRow(null, null, null, $target, $description);
  }

  /**
   * Renders one status as an icon beside its text, with the note on its own
   * line underneath.
   *
   * `PHUIStatusListView` puts the note in a second column beside text that
   * never wraps, which squeezes the note past the panel on a narrow or zoomed
   * page. A row without an icon keeps the icon column empty so its text still
   * lines up with the rows above it.
   */
  private function newStatusRow(
    ?string $icon,
    ?string $color,
    ?string $label,
    $target,
    $note) {

    $icon_view = null;
    if ($icon !== null) {
      $icon_view = id(new PHUIIconView())
        ->setIcon($icon.' '.$color);

      if ($label !== null) {
        Javelin::initBehavior('phabricator-tooltips');
        $icon_view
          ->addSigil('has-tooltip')
          ->setMetadata(
            array(
              'tip' => $label,
              'size' => 240,
            ));
      }
    }

    $note_view = null;
    if ($note !== null && $note !== '') {
      $note_view = phutil_tag(
        'div',
        array(
          'class' => 'merge-conflict-status-note',
        ),
        $note);
    }

    return phutil_tag(
      'div',
      array(
        'class' => 'merge-conflict-status-row',
      ),
      array(
        phutil_tag(
          'div',
          array(
            'class' => 'merge-conflict-status-icon',
          ),
          $icon_view),
        phutil_tag(
          'div',
          array(
            'class' => 'merge-conflict-status-body',
          ),
          array(
            phutil_tag('div', array(), $target),
            $note_view,
          )),
      ));
  }

  /**
   * Describes the inputs a verdict was computed from: the diff that was checked
   * and the base commit the stack was merged from. Returns `null` when the
   * payload records neither, so the caller can leave the note empty.
   */
  public static function newCheckedAgainstDescription(
    ?int $diff_id,
    ?string $base_commit_name): ?string {

    $has_base = phutil_nonempty_string($base_commit_name);

    if ($diff_id && $has_base) {
      return pht('Diff %d, based on %s', $diff_id, $base_commit_name);
    }

    if ($diff_id) {
      return pht('Diff %d', $diff_id);
    }

    if ($has_base) {
      return pht('Based on %s', $base_commit_name);
    }

    return null;
  }

  /**
   * Abbreviates the recorded base commit the way the rest of the interface
   * abbreviates commits, so the hash here is recognisable next to one in
   * Diffusion.
   */
  private function newBaseCommitName(array $value): ?string {
    $base_commit = idx($value, self::KEY_BASE_COMMIT);
    if (!phutil_nonempty_string($base_commit)) {
      return null;
    }

    $repository = $this->getRevisionRepository();
    if (!$repository) {
      return $base_commit;
    }

    // Format the name without the repository scope, since the field is already
    // being read in the context of one repository's revision.
    return $repository->formatCommitName($base_commit, true);
  }

/* -(  Conduit  )------------------------------------------------------------ */

  public function shouldAppearInConduitDictionary() {
    return true;
  }

  public function getConduitDictionaryValue() {
    if (!$this->isEnabledForRevisionRepository()) {
      return null;
    }

    // A revision that will never land has no useful mergeability, and closing
    // one attaches a new commit-derived diff that would leave the stored
    // status looking permanently stale. The property view hides it for the
    // same reason.
    if ($this->isRevisionClosed()) {
      return null;
    }

    $value = $this->getValue();
    if (!is_array($value)) {
      return null;
    }

    // Lando warns from this payload alone, so answer the question it would
    // otherwise have to work out for itself: does this verdict still describe
    // the revision's current diff?
    $value[self::KEY_IS_STALE] = $this->isStatusStale($value);

    // Redact before deriving the hint, since the hint is built from fields
    // that describe restricted ancestors.
    $value = $this->newViewerSafeValue($value);

    // Lando shows its own warning, so hand it the same advice rather than
    // making it reimplement the mapping from reason code to remedy.
    $value[self::KEY_HINT] = self::newHintForValue(
      $value,
      $value[self::KEY_IS_STALE]);

    // The stack is an implementation detail of the currency check, and it
    // names the ancestors' diffs. `isStale` above already answers the only
    // question a caller has about it.
    unset($value[self::KEY_STACK_DIFF_PHIDS]);

    return $value;
  }

/* -(  Policy  )------------------------------------------------------------- */

  /**
   * Redacts the verdict's explanation when it describes revisions the reader
   * is not allowed to see.
   *
   * The check runs as the omnipotent viewer, so the reason it wrote names the
   * monograms of ancestors and of the revision whose landing commit it merged
   * from. On a revision stacked on a restricted one, that hands every reader
   * of this revision the restricted one's monogram. The verdict itself is
   * still reported: it describes this revision's own landing, which the reader
   * is entitled to know about.
   */
  private function newViewerSafeValue(array $value): array {
    if ($this->isCheckedStackVisible($value)) {
      return $value;
    }

    return self::newRedactedValue($value);
  }

  /**
   * Strips everything that describes the checked stack rather than this
   * revision's own landing.
   *
   * The reason code gives away an ancestor's state (landed, abandoned), and the
   * base diff tooling describes the diff at the bottom of the stack, which may
   * be restricted. Clearing them also clears the hint derived from them.
   */
  public static function newRedactedValue(array $value): array {
    $value[self::KEY_REASON] = pht(
      'This revision lands on top of revisions you do not have permission '.
      'to see, so what the check ran against is not shown.');
    $value[self::KEY_REASON_CODE] = null;
    $value[self::KEY_BASE_DIFF_CREATION_METHOD] = null;
    $value[self::KEY_BASE_DIFF_SOURCE_CONTROL_SYSTEM] = null;

    return $value;
  }

  /**
   * Whether the reader can see every revision the verdict depended on: the
   * ancestors whose patches were applied, and the revision whose landing
   * commit was used as the merge base.
   *
   * Loading them as the reader rather than as the omnipotent viewer is itself
   * the policy check, since a restricted object does not come back.
   */
  private function isCheckedStackVisible(array $value): bool {
    $viewer = $this->getViewer();
    if (!$viewer) {
      // With no viewer to check against, assume the strictest answer rather
      // than disclosing something on the strength of a missing check.
      return false;
    }

    $dependencies = self::newCheckedDependencyPHIDs($value);
    $viewer_key = $viewer->getCacheFragment();

    // Loading as the reader is the policy check: a diff inherits its
    // revision's view policy, so one belonging to a restricted revision does
    // not come back.
    $visible_diffs = self::loadForRequest(
      'merge-conflict.visible-diff.'.$viewer_key.'.',
      idx($dependencies, 'diffPHIDs'),
      function (array $phids) use ($viewer) {
        $diffs = id(new DifferentialDiffQuery())
          ->setViewer($viewer)
          ->withPHIDs($phids)
          ->execute();
        return self::newVisibilityMap($phids, $diffs);
      });
    if (in_array(false, $visible_diffs, true)) {
      return false;
    }

    $visible_revisions = self::loadForRequest(
      'merge-conflict.visible-revision.'.$viewer_key.'.',
      idx($dependencies, 'revisionPHIDs'),
      function (array $phids) use ($viewer) {
        $revisions = id(new DifferentialRevisionQuery())
          ->setViewer($viewer)
          ->withPHIDs($phids)
          ->execute();
        return self::newVisibilityMap($phids, $revisions);
      });
    if (in_array(false, $visible_revisions, true)) {
      return false;
    }

    return true;
  }

  private static function newVisibilityMap(array $phids, array $objects) {
    $visible = mpull($objects, null, 'getPHID');

    $map = array();
    foreach ($phids as $phid) {
      $map[$phid] = isset($visible[$phid]);
    }
    return $map;
  }

  /**
   * Returns the value of each key from the request cache, loading the missing
   * ones with `$load`, which must return a non-null value for each key it is
   * given. The verdicts of the revisions of a stack depend on the same diffs
   * and revisions, so a page of them loads each one once.
   */
  private static function loadForRequest(
    string $prefix,
    array $keys,
    callable $load): array {

    $cache = PhabricatorCaches::getRequestCache();

    $values = array();
    $missing = array();
    foreach ($keys as $key) {
      $value = $cache->getKey($prefix.$key);
      if ($value === null) {
        $missing[] = $key;
      } else {
        $values[$key] = $value;
      }
    }

    if ($missing) {
      $loaded = $load($missing);

      $writes = array();
      foreach ($missing as $key) {
        $values[$key] = $loaded[$key];
        $writes[$prefix.$key] = $loaded[$key];
      }
      $cache->setKeys($writes);
    }

    return $values;
  }

  /**
   * The objects a verdict's reason can name, as a map of `diffPHIDs` and
   * `revisionPHIDs`: the diffs of the ancestors whose patches were applied,
   * and the revision whose landing commit was used as the merge base.
   *
   * The revision's own diff is left out, since a reader who is being shown the
   * verdict can already see that.
   */
  public static function newCheckedDependencyPHIDs(array $value): array {
    $diff_phids = idx($value, self::KEY_STACK_DIFF_PHIDS);
    if (!is_array($diff_phids)) {
      $diff_phids = array();
    }

    $diff_phids = array_values(
      array_diff($diff_phids, array(idx($value, self::KEY_DIFF_PHID))));

    $revision_phids = array();
    $base_revision_phid = idx($value, self::KEY_BASE_REVISION_PHID);
    if (phutil_nonempty_string($base_revision_phid)) {
      $revision_phids[] = $base_revision_phid;
    }

    return array(
      'diffPHIDs' => $diff_phids,
      'revisionPHIDs' => $revision_phids,
    );
  }

/* -(  Helpers  )------------------------------------------------------------ */

  /**
   * Whether merge conflict detection is turned on for this revision's
   * repository, so a per-repository rollout does not leave statuses showing on
   * repositories that are no longer being checked.
   */
  private function isEnabledForRevisionRepository(): bool {
    $repository = $this->getRevisionRepository();
    if (!$repository) {
      return false;
    }

    return RevisionMergeConflictWorker::isEnabledForRepository($repository);
  }

  /**
   * Returns the repository of the revision this field is attached to, or `null`
   * if the field is attached to something else or the revision has no
   * repository.
   */
  private function getRevisionRepository(): ?PhabricatorRepository {
    $object = $this->getObject();
    if (!($object instanceof DifferentialRevision)) {
      return null;
    }

    return $object->getRepository();
  }

  /**
   * Whether the revision has reached a state it will never land from, in which
   * case there is nothing useful to display.
   */
  private function isRevisionClosed(): bool {
    $object = $this->getObject();
    if (!($object instanceof DifferentialRevision)) {
      return false;
    }

    // `isClosed` covers abandoned revisions too.
    return $object->isClosed();
  }

  /**
   * Whether the stored verdict was computed against diffs that are no longer
   * current, in which case a fresh check is already queued and this answer is
   * only a best guess until it lands.
   *
   * The verdict covers the whole stack, so a revision below this one receiving
   * a new diff invalidates it just as surely as this revision doing so. Lando
   * lands from this payload, so missing that case would permit exactly the
   * failure this field exists to prevent.
   */
  private function isStatusStale(array $value): bool {
    $object = $this->getObject();
    if (!($object instanceof DifferentialRevision)) {
      return false;
    }

    // Read the PHID column rather than the attached diff: this also runs over
    // Conduit, where the active diff is not necessarily loaded.
    $is_stale = self::isCheckedDiffStale(
      idx($value, self::KEY_DIFF_PHID),
      $object->getActiveDiffPHID());
    if ($is_stale) {
      return true;
    }

    return $this->isCheckedStackStale($value);
  }

  /**
   * Whether any revision whose patch the verdict included has been updated
   * since. Every stored stack diff has to still be its own revision's active
   * diff for the verdict to describe what would land today.
   *
   * Costs two queries, so it only runs for a revision that was actually
   * checked as part of a stack: a standalone revision's stored stack is just
   * its own diff, which `isStatusStale` has already compared.
   */
  private function isCheckedStackStale(array $value): bool {
    $checked_phids = idx($value, self::KEY_STACK_DIFF_PHIDS);
    if (!is_array($checked_phids) || count($checked_phids) < 2) {
      return false;
    }

    // Comparing PHIDs discloses nothing, and a verdict must not read as fresh
    // just because the reader cannot see a revision below it.
    $viewer = PhabricatorUser::getOmnipotentUser();

    $revision_ids = self::loadForRequest(
      'merge-conflict.diff-revision.',
      $checked_phids,
      function (array $phids) use ($viewer) {
        $diffs = id(new DifferentialDiffQuery())
          ->setViewer($viewer)
          ->withPHIDs($phids)
          ->execute();
        $diffs = mpull($diffs, null, 'getPHID');

        $map = array();
        foreach ($phids as $phid) {
          $diff = idx($diffs, $phid);
          $map[$phid] = $diff ? (int)$diff->getRevisionID() : 0;
        }
        return $map;
      });
    if (in_array(0, $revision_ids, true)) {
      // A diff the verdict was computed from has gone away, or is no longer
      // attached to a revision, so we cannot show that the verdict still
      // holds.
      return true;
    }

    $active_diff_phids = self::loadForRequest(
      'merge-conflict.active-diff.',
      array_values(array_unique($revision_ids)),
      function (array $ids) use ($viewer) {
        $revisions = id(new DifferentialRevisionQuery())
          ->setViewer($viewer)
          ->withIDs($ids)
          ->needActiveDiffs(true)
          ->execute();
        $revisions = mpull($revisions, null, 'getID');

        $map = array();
        foreach ($ids as $id) {
          $revision = idx($revisions, $id);
          $map[$id] = $revision ? (string)$revision->getActiveDiffPHID() : '';
        }
        return $map;
      });

    $current_diff_phids = array();
    foreach ($revision_ids as $diff_phid => $revision_id) {
      $current_diff_phids[$diff_phid] = $active_diff_phids[$revision_id];
    }

    return self::isCheckedStackStaleForDiffs(
      $checked_phids,
      $current_diff_phids);
  }

  /**
   * Compares the diffs a verdict was computed from against the current active
   * diff of each of their revisions, given as a map from checked diff PHID to
   * the current one. A diff missing from the map could not be resolved at all,
   * which is reported as stale rather than assumed current.
   */
  public static function isCheckedStackStaleForDiffs(
    array $checked_diff_phids,
    array $current_diff_phids): bool {

    foreach ($checked_diff_phids as $checked_phid) {
      $current_phid = idx($current_diff_phids, $checked_phid);
      if (!phutil_nonempty_string($current_phid)) {
        return true;
      }

      if ($current_phid !== $checked_phid) {
        return true;
      }
    }

    return false;
  }

  /**
   * Compares the diff a verdict was computed against with the revision's
   * current active diff. Either one being unknown is reported as fresh, since
   * we would rather show a verdict than cast doubt on one we cannot check.
   */
  public static function isCheckedDiffStale(
    ?string $checked_diff_phid,
    ?string $active_diff_phid): bool {

    if (!phutil_nonempty_string($checked_diff_phid)) {
      return false;
    }

    if (!phutil_nonempty_string($active_diff_phid)) {
      return false;
    }

    return ($checked_diff_phid !== $active_diff_phid);
  }

}
