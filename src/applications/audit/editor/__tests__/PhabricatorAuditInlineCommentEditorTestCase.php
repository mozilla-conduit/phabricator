<?php

final class PhabricatorAuditInlineCommentEditorTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testDoneStateSurvivesFirstReply() {
    // See T16847. Marking an inline "Done" and publishing the first reply to
    // it in the same submission should leave the inline marked "Done".

    $author = $this->generateNewTestUser();
    $auditor = $this->generateNewTestUser();
    $commit = $this->newCommit($author);

    $parent = $this->newInline($commit, $auditor)
      ->setContent('Please fix this.')
      ->save();
    $this->publishInlines($commit, $auditor);

    $parent = $this->loadComment($parent->getPHID());
    $this->assertTrue((bool)$parent->getTransactionPHID());
    $this->assertEqual(0, (int)$parent->getHasReplies());

    $parent
      ->setFixedState(PhabricatorInlineComment::STATE_DRAFT)
      ->save();

    $this->newInline($commit, $author)
      ->setReplyToCommentPHID($parent->getPHID())
      ->setFixedState(PhabricatorInlineComment::STATE_DRAFT)
      ->setContent('Fixed.')
      ->save();
    $this->publishInlines($commit, $author);

    $parent = $this->loadComment($parent->getPHID());
    $this->assertEqual(
      PhabricatorInlineComment::STATE_DONE,
      $parent->getFixedState());
    $this->assertEqual(1, (int)$parent->getHasReplies());
  }

  private function newCommit(PhabricatorUser $author) {
    $repository = PhabricatorRepository::initializeNewRepository($author)
      ->setVersionControlSystem(PhabricatorRepositoryType::REPOSITORY_TYPE_GIT)
      ->setName('Test Repository')
      ->save();

    $commit = id(new PhabricatorRepositoryCommit())
      ->setRepositoryID($repository->getID())
      ->setCommitIdentifier(str_repeat('a', 40))
      ->setEpoch(time())
      ->setAuthorPHID($author->getPHID())
      ->setSummary('Test commit')
      ->save();

    id(new PhabricatorRepositoryCommitData())
      ->setCommitID($commit->getID())
      ->setCommitMessage('Test commit')
      ->save();

    return $commit->attachRepository($repository)->attachAudits(array());
  }

  private function newInline(
    PhabricatorRepositoryCommit $commit,
    PhabricatorUser $actor) {

    return id(new PhabricatorAuditInlineComment())
      ->setAuthorPHID($actor->getPHID())
      ->setCommitPHID($commit->getPHID())
      ->setPathID(1)
      ->setIsNewFile(1)
      ->setLineNumber(1)
      ->setLineLength(0);
  }

  private function publishInlines(
    PhabricatorRepositoryCommit $commit,
    PhabricatorUser $actor) {

    $xactions = $this->newEditor($actor)->newAutomaticInlineTransactions(
      $commit,
      PhabricatorAuditActionConstants::INLINE,
      new DiffusionDiffInlineCommentQuery());
    $this->assertTrue((bool)$xactions);

    $this->newEditor($actor)->applyTransactions($commit, $xactions);
  }

  private function newEditor(PhabricatorUser $actor) {
    return id(new PhabricatorAuditEditor())
      ->setActor($actor)
      ->setContentSource($this->newContentSource())
      ->setIsSilent(true);
  }

  private function loadComment($phid) {
    return id(new PhabricatorAuditTransactionComment())->loadOneWhere(
      'phid = %s',
      $phid);
  }

}
