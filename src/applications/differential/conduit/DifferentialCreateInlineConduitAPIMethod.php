<?php

final class DifferentialCreateInlineConduitAPIMethod
  extends DifferentialConduitAPIMethod {

  public function getAPIMethodName() {
    return 'differential.createinline';
  }

  public function getMethodDescription() {
    return pht(
      'Save an inline comment on a Differential revision as a draft. Only '.
      'you can see it until you submit your review, in the web UI or with '.
      '"differential.createcomment" and "attach_inlines". Pass '.
      '"suggestionText" to suggest replacing the commented lines, or an '.
      'empty "suggestionText" with "content" explaining why to suggest '.
      'deleting them.');
  }

  protected function defineParamTypes() {
    return array(
      'revisionID' => 'optional revisionid',
      'diffID'     => 'optional diffid',
      'filePath'   => 'required string',
      'isNewFile'  => 'required bool',
      'lineNumber' => 'required int',
      'lineLength' => 'optional int',
      'content'    => 'required string',
      'suggestionText' => 'optional string',
    );
  }

  protected function defineReturnType() {
    return 'nonempty dict';
  }

  protected function defineErrorTypes() {
    return array(
      'ERR-BAD-REVISION' => pht(
        'Bad revision ID.'),
      'ERR-BAD-DIFF'     => pht(
        'Bad diff ID, or diff does not belong to revision.'),
      'ERR-NEED-DIFF'    => pht(
        'Neither revision ID nor diff ID was provided.'),
      'ERR-NEED-FILE'    => pht(
        'A file path was not provided.'),
      'ERR-BAD-FILE'     => pht(
        "Requested file doesn't exist in this revision."),
      'ERR-BAD-CONTENT' => pht(
        'The content or suggestion text is not valid.'),
    );
  }

  protected function execute(ConduitAPIRequest $request) {
    $rid = $request->getValue('revisionID');
    $did = $request->getValue('diffID');

    if ($rid) {
      // Given both a revision and a diff, check that they match.
      // Given only a revision, find the active diff.
      $revision = id(new DifferentialRevisionQuery())
        ->setViewer($request->getUser())
        ->withIDs(array($rid))
        ->executeOne();
      if (!$revision) {
        throw new ConduitException('ERR-BAD-REVISION');
      }

      if (!$did) { // did not!
        $diff = $revision->loadActiveDiff();
        $did = $diff->getID();
      } else { // did too!
        $diff = id(new DifferentialDiff())->load($did);
        if (!$diff || $diff->getRevisionID() != $rid) {
          throw new ConduitException('ERR-BAD-DIFF');
        }
      }
    } else if ($did) {
      // Given only a diff, find the parent revision. Load it as the caller,
      // so they can only comment on revisions they can see.
      $diff = id(new DifferentialDiffQuery())
        ->setViewer($request->getUser())
        ->withIDs(array($did))
        ->withHasRevision(true)
        ->executeOne();
      if (!$diff) {
        throw new ConduitException('ERR-BAD-DIFF');
      }
      $revision = $diff->getRevision();
    } else {
      // Given neither, bail.
      throw new ConduitException('ERR-NEED-DIFF');
    }

    $file = $request->getValue('filePath');
    if (!$file) {
      throw new ConduitException('ERR-NEED-FILE');
    }
    $changes = id(new DifferentialChangeset())->loadAllWhere(
      'diffID = %d',
      $did);
    $cid = null;
    foreach ($changes as $id => $change) {
      if ($file == $change->getFilename()) {
        $cid = $id;
      }
    }
    if ($cid == null) {
      throw new ConduitException('ERR-BAD-FILE');
    }

    $viewer = $request->getUser();

    // Check the content the way differential.revision.edit does. An inline
    // with no content would be saved, but never shown or submitted.
    try {
      $state = DifferentialInlineComment::newContentStateFromConduit(
        $request->getValue('content'),
        $request->getValue('suggestionText'));
    } catch (Exception $ex) {
      throw id(new ConduitException('ERR-BAD-CONTENT'))
        ->setErrorDescription($ex->getMessage());
    }

    $inline = id(new DifferentialInlineComment())
      ->setRevision($revision)
      ->setChangesetID($cid)
      ->setAuthorPHID($viewer->getPHID())
      ->setContentState($state)
      ->setIsNewFile((int)$request->getValue('isNewFile'))
      ->setLineNumber($request->getValue('lineNumber'))
      ->setLineLength($request->getValue('lineLength', 0));

    // Save the draft the way the web UI does. Recording the saved state lets
    // the browser tell whether an edit to the draft changed anything, and
    // synchronizing the draft engine marks the revision as having a draft.
    $inline->setCommittedContentState($inline->getContentState());

    // The web UI marks the inlines of the revision's author as done.
    if ($viewer->getPHID() === $revision->getAuthorPHID()) {
      $inline->setFixedState(PhabricatorInlineComment::STATE_DRAFT);
    }

    $inline->openTransaction();
      $inline->save();

      $revision->newDraftEngine()
        ->setObject($revision)
        ->setViewer($viewer)
        ->synchronize();
    $inline->saveTransaction();

    // Load everything again, just to be safe.
    $changeset = id(new DifferentialChangeset())
      ->load($inline->getChangesetID());

    $result = $this->buildInlineInfoDictionary($inline, $changeset);

    // Every inline saved here is a draft until its author submits a review.
    $result['isDraft'] = true;
    $result['suggestionText'] = $inline->getStorageObject()
      ->getSuggestionText();

    return $result;
  }

}
