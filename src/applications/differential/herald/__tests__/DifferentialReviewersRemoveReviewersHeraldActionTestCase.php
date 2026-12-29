<?php

final class DifferentialReviewersRemoveReviewersHeraldActionTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testRemovesOnlyReviewersWhoHaveNotActed() {
    $author = $this->generateNewTestUser();
    $pending = $this->generateNewTestUser();
    $accepted = $this->generateNewTestUser();

    $revision = DifferentialRevision::initializeNewRevision($author);
    $this->applyTransactions(
      $author,
      $revision,
      array(
        $this->newTransaction(
          DifferentialRevisionTitleTransaction::TRANSACTIONTYPE,
          pht('Test revision')),
        $this->newTransaction(
          DifferentialRevisionUpdateTransaction::TRANSACTIONTYPE,
          $this->newDiff($author)->getPHID()),
      ));

    $this->applyTransactions(
      $author,
      $this->reloadRevision($revision),
      array(
        $this->newTransaction(
          DifferentialRevisionReviewersTransaction::TRANSACTIONTYPE,
          array('+' => array($pending->getPHID(), $accepted->getPHID()))),
        $this->newTransaction(
          DifferentialRevisionRequestReviewTransaction::TRANSACTIONTYPE,
          true),
      ));

    $this->applyTransactions(
      $accepted,
      $this->reloadRevision($revision, $accepted),
      array(
        $this->newTransaction(
          DifferentialRevisionAcceptTransaction::TRANSACTIONTYPE,
          true),
      ));

    $this->newRemoveReviewersRule(
      $author,
      array($pending->getPHID(), $accepted->getPHID()));

    // Any edit runs Herald.
    $this->applyTransactions(
      $author,
      $this->reloadRevision($revision),
      array(
        $this->newTransaction(
          DifferentialRevisionTitleTransaction::TRANSACTIONTYPE,
          pht('Retitled revision')),
      ));

    $reviewers = $this->reloadRevision($revision)->getReviewers();

    $this->assertFalse(
      isset($reviewers[$pending->getPHID()]),
      pht('A reviewer who has not acted should be removed.'));
    $this->assertTrue(
      isset($reviewers[$accepted->getPHID()]),
      pht('A reviewer who has accepted should be kept.'));
  }

  public function testPersonalRulesCannotUseTheAction() {
    $action = new DifferentialReviewersRemoveReviewersHeraldAction();

    $this->assertFalse(
      $action->supportsRuleType(HeraldRuleTypeConfig::RULE_TYPE_PERSONAL));
    $this->assertTrue(
      $action->supportsRuleType(HeraldRuleTypeConfig::RULE_TYPE_GLOBAL));
  }

  private function newRemoveReviewersRule(
    PhabricatorUser $author,
    array $reviewer_phids) {

    $rule = id(new HeraldRule())
      ->setName(pht('Remove reviewers'))
      ->setAuthorPHID($author->getPHID())
      ->setContentType(
        id(new HeraldDifferentialRevisionAdapter())->getAdapterContentType())
      ->setMustMatchAll(1)
      ->setRepetitionPolicyStringConstant(HeraldRule::REPEAT_EVERY)
      ->setRuleType(HeraldRuleTypeConfig::RULE_TYPE_GLOBAL)
      ->save();

    $rule->saveConditions(
      array(
        id(new HeraldCondition())
          ->setFieldName(DifferentialRevisionTitleHeraldField::FIELDCONST)
          ->setFieldCondition(HeraldAdapter::CONDITION_CONTAINS)
          ->setValue('revision'),
      ));

    $rule->saveActions(
      array(
        id(new HeraldActionRecord())
          ->setAction(
            DifferentialReviewersRemoveReviewersHeraldAction::ACTIONCONST)
          ->setTarget($reviewer_phids),
      ));

    return $rule;
  }

  private function newDiff(PhabricatorUser $author) {
    $raw_diff = <<<EODIFF
diff --git a/fruit b/fruit
new file mode 100644
index 0000000..1c0f49d
--- /dev/null
+++ b/fruit
@@ -0,0 +1 @@
+apple
EODIFF;

    $changes = id(new ArcanistDiffParser())->parseDiff($raw_diff);

    return DifferentialDiff::newFromRawChanges($author, $changes)
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();
  }

  private function newTransaction($type, $value) {
    return id(new DifferentialTransaction())
      ->setTransactionType($type)
      ->setNewValue($value);
  }

  private function applyTransactions(
    PhabricatorUser $actor,
    DifferentialRevision $revision,
    array $xactions) {

    id(new DifferentialTransactionEditor())
      ->setActor($actor)
      ->setContentSource($this->newContentSource())
      ->setContinueOnNoEffect(true)
      ->setContinueOnMissingFields(true)
      ->applyTransactions($revision, $xactions);
  }

  private function reloadRevision(
    DifferentialRevision $revision,
    ?PhabricatorUser $viewer = null) {

    if (!$viewer) {
      $viewer = PhabricatorUser::getOmnipotentUser();
    }

    return id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withPHIDs(array($revision->getPHID()))
      ->needReviewers(true)
      ->needReviewerAuthority(true)
      ->needActiveDiffs(true)
      ->executeOne();
  }

}
