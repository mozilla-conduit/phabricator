<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * A review a client makes from a patch of proposed changes: changes to the
 * files of the revision become suggestions, and the other changes go in the
 * overall comment as a diff.
 *
 * The diff shows whole files, so a suggestion can replace lines around the
 * revision's changes, like the test it folds here. Phabricator drops empty
 * suggestions, so a deletion without a comment also covers the next line, and
 * keeps it.
 */
final class DifferentialReviewFromPatchTestCase extends PhabricatorTestCase {

  const ENCODER = 'encoder/encoder.cpp';
  const MOZ_BUILD = 'encoder/moz.build';
  const TEST_FILE = 'encoder/test_encoder.cpp';

  const KEPT_LINE = "  return Configure();\n";
  const FINAL_LIBRARY = "FINAL_LIBRARY = \"xul\"\n";
  const EXPLANATION = 'The library does more than realtime now.';
  const LABEL = 'review-tool';

  const FOLDED_TEST = <<<EOTEST
TEST(Encoder, Encodes) {
  for (Usage usage : {Usage::Realtime, Usage::Record}) {
    Encoder encoder(usage);
    EXPECT_TRUE(encoder.Encode());
  }
}

EOTEST;

  const OTHER_CHANGES = <<<EOCOMMENT
Other suggested changes:

```lang=diff
diff --git a/tools/generate_sources.sh b/tools/generate_sources.sh
--- a/tools/generate_sources.sh
+++ b/tools/generate_sources.sh
@@ -1,3 +1,2 @@
 #!/bin/sh
-realtime_only=1
 set -e
```
EOCOMMENT;

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testSaveAReviewAgainAndSubmitIt() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $diff_id = (int)$revision->loadActiveDiff()->getID();

    // A comment the reviewer started in the browser.
    $this->editDrafts($reviewer, $revision, array(
      'inlines' => array(
        array(
          'path' => self::ENCODER,
          'line' => 1,
          'content' => 'Is this still needed?',
        ),
      ),
    ));

    // A deletion without a comment would be dropped, so it is refused.
    $caught = null;
    try {
      $this->editDrafts($reviewer, $revision, array(
        'inlines' => array(
          array(
            'path' => self::MOZ_BUILD,
            'line' => 2,
            'length' => 2,
            'suggestionText' => '',
          ),
        ),
      ));
    } catch (ConduitException $ex) {
      $caught = $ex;
    }
    $this->assertTrue($caught instanceof ConduitException);
    $this->assertEqual('ERR-BAD-INLINE', $caught->getMessage());

    $comment = "Thanks! A few suggestions.\n\n".self::OTHER_CHANGES;
    $pending = $this->editDrafts($reviewer, $revision, array(
      'comment' => $comment,
      'label' => self::LABEL,
      'inlines' => $this->suggestions(''),
    ));
    $this->assertEqual($comment, $pending['comment']);
    $this->assertEqual(
      array(
        array(self::ENCODER, 1, 1, 'Is this still needed?', null),
        array(self::ENCODER, 2, 4, '', self::KEPT_LINE),
        array(self::MOZ_BUILD, 2, 3, '', self::FINAL_LIBRARY),
        array(self::TEST_FILE, 5, 8, '', self::FOLDED_TEST),
      ),
      $this->describeInlines($pending['inlines']));
    foreach ($pending['inlines'] as $inline) {
      $this->assertEqual($diff_id, $inline['diff']['id']);
      $this->assertEqual(true, $inline['isNewFile']);
      $this->assertEqual(null, $inline['replyToCommentPHID']);
    }

    $this->assertEqual(self::LABEL, $pending['commentLabel']);
    $this->assertEqual(
      array(null, self::LABEL, self::LABEL, self::LABEL),
      ipull($pending['inlines'], 'label'));

    // The reviewer rewords the review and explains the first deletion, which
    // then no longer keeps the next line. Saving the review again replaces
    // what the client saved before, in one call, and keeps the comment started
    // in the browser.
    $previous = $comment;
    $comment = "Thanks! Some suggestions.\n\n".self::OTHER_CHANGES;
    $pending = $this->editDrafts($reviewer, $revision, array(
      'label' => self::LABEL,
      'comment' => $comment,
      'inlines' => $this->suggestions(self::EXPLANATION),
      'inlineMode' => 'replace',
    ));
    $this->assertEqual($comment, $pending['comment']);
    $this->assertEqual($previous, $pending['previousComment']);
    $this->assertEqual(self::LABEL, $pending['previousCommentLabel']);
    $expected = array(
      array(self::ENCODER, 1, 1, 'Is this still needed?', null),
      array(self::ENCODER, 2, 3, self::EXPLANATION, ''),
      array(self::MOZ_BUILD, 2, 3, '', self::FINAL_LIBRARY),
      array(self::TEST_FILE, 5, 8, '', self::FOLDED_TEST),
    );
    $this->assertEqual($expected, $this->describeInlines($pending['inlines']));

    // This legacy method publishes the message we supply and the saved
    // inlines. Unlike the web UI it leaves the comment box alone.
    $this->callConduit($reviewer, 'differential.createcomment', array(
      'revision_id' => $revision->getID(),
      'message' => $pending['comment'],
      'attach_inlines' => true,
    ));
    $remaining = $this->editDrafts($reviewer, $revision, array());
    $this->assertEqual(array(), $remaining['inlines']);
    $this->assertEqual($comment, $remaining['comment']);
    $this->assertEqual(self::LABEL, $remaining['commentLabel']);
    $published = array();
    foreach ($this->loadInlines($author, $revision) as $inline) {
      $fields = $inline['fields'];
      $published[] = array(
        $fields['path'],
        $fields['line'],
        $fields['length'],
        $inline['comments'][0]['content']['raw'],
        $fields['suggestionText'],
      );
    }
    // The inlines of one edit come in no particular order.
    sort($expected);
    sort($published);
    $this->assertEqual($expected, $published);
  }

  public function testPublishAReviewInOneEdit() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $diff_id = (int)$revision->loadActiveDiff()->getID();
    $this->editTestRevision($author, $revision, array(
      array('type' => 'request-review', 'value' => true),
    ));

    // The suggestions saved as drafts above publish as they are.
    $transactions = array(
      array('type' => 'reject', 'value' => true),
      array(
        'type' => 'comment',
        'value' => "Thanks! A few suggestions.\n\n".self::OTHER_CHANGES,
      ),
    );
    foreach ($this->suggestions('') as $suggestion) {
      $transactions[] = array(
        'type' => 'inline',
        'value' => $suggestion,
      );
    }
    $this->editTestRevision($reviewer, $revision, $transactions);

    $published = array();
    foreach ($this->loadInlines($author, $revision) as $inline) {
      $fields = $inline['fields'];
      $this->assertEqual($diff_id, $fields['diff']['id']);
      $published[] = array(
        $fields['path'],
        $fields['line'],
        $fields['length'],
        $fields['suggestionText'],
      );
    }
    $expected = array(
      array(self::ENCODER, 2, 4, self::KEPT_LINE),
      array(self::MOZ_BUILD, 2, 3, self::FINAL_LIBRARY),
      array(self::TEST_FILE, 5, 8, self::FOLDED_TEST),
    );
    sort($expected);
    sort($published);
    $this->assertEqual($expected, $published);

    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($author)
      ->withIDs(array($revision->getID()))
      ->needReviewers(true)
      ->executeOne();
    $this->assertTrue($revision->isNeedsRevision());
    $reviewers = $revision->getReviewers();
    $this->assertTrue(
      $reviewers[$reviewer->getPHID()]->isRejected(
        $revision->getActiveDiffPHID()));
  }

  /**
   * The suggestions of the review, as `differential.editdrafts` saves them
   * and `differential.revision.edit` publishes them. Without a comment, the
   * deletion in encoder.cpp keeps line 5.
   */
  private function suggestions($deletion_comment) {
    $deletion = array(
      'path' => self::ENCODER,
      'line' => 2,
      'length' => 4,
      'suggestionText' => self::KEPT_LINE,
    );
    if (strlen($deletion_comment)) {
      $deletion = array(
        'length' => 3,
        'content' => $deletion_comment,
        'suggestionText' => '',
      ) + $deletion;
    }

    return array(
      $deletion,
      array(
        'path' => self::MOZ_BUILD,
        'line' => 2,
        'length' => 3,
        'suggestionText' => self::FINAL_LIBRARY,
      ),
      array(
        'path' => self::TEST_FILE,
        'line' => 5,
        'length' => 8,
        'suggestionText' => self::FOLDED_TEST,
      ),
    );
  }

  private function describeInlines(array $inlines) {
    $described = array();
    foreach ($inlines as $inline) {
      $described[] = array(
        $inline['path'],
        $inline['line'],
        $inline['length'],
        $inline['content'],
        $inline['suggestionText'],
      );
    }
    return $described;
  }

  private function editDrafts(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $params) {

    return $this->callConduit(
      $viewer,
      'differential.editdrafts',
      $params + array(
        'revisionID' => $revision->getID(),
      ));
  }

  private function loadInlines(
    PhabricatorUser $viewer,
    DifferentialRevision $revision) {

    $result = $this->callConduit($viewer, 'transaction.search', array(
      'objectIdentifier' => $revision->getPHID(),
    ));

    $inlines = array();
    foreach ($result['data'] as $xaction) {
      if ($xaction['type'] === 'inline') {
        $inlines[] = $xaction;
      }
    }
    return $inlines;
  }

  private function callConduit(
    PhabricatorUser $viewer,
    $method,
    array $params) {

    return id(new ConduitCall($method, $params))
      ->setUser($viewer)
      ->execute();
  }

  /**
   * A revision whose diff shows the whole files it changes.
   */
  private function newRevision(PhabricatorUser $author) {
    $raw_diff = <<<EODIFF
diff --git a/encoder/encoder.cpp b/encoder/encoder.cpp
index 1111111..2222222 100644
--- a/encoder/encoder.cpp
+++ b/encoder/encoder.cpp
@@ -1,6 +1,6 @@
 bool Encoder::Init() {
   if (mLowLatency) {
     mConfig.deadline = 1;  // The library only does realtime.
   }
-  return true;
+  return Configure();
 }
diff --git a/encoder/moz.build b/encoder/moz.build
index 3333333..4444444 100644
--- a/encoder/moz.build
+++ b/encoder/moz.build
@@ -1,4 +1,4 @@
-SOURCES += ["old_encoder.cpp"]
+SOURCES += ["encoder.cpp"]
 if CONFIG["ENCODER_REALTIME_ONLY"]:
     DEFINES["REALTIME_ONLY"] = True
 FINAL_LIBRARY = "xul"
diff --git a/encoder/test_encoder.cpp b/encoder/test_encoder.cpp
index 5555555..6666666 100644
--- a/encoder/test_encoder.cpp
+++ b/encoder/test_encoder.cpp
@@ -1,8 +1,12 @@
 #include "encoder.h"
 TEST(Encoder, Inits) {
   EXPECT_TRUE(Init());
 }
 TEST(Encoder, EncodesRealtime) {
   Encoder encoder(Usage::Realtime);
   EXPECT_TRUE(encoder.Encode());
 }
+TEST(Encoder, EncodesRecord) {
+  Encoder encoder(Usage::Record);
+  EXPECT_TRUE(encoder.Encode());
+}
EODIFF;

    return $this->generateNewTestRevision(
      $author,
      $this->generateNewTestDiff($author, $raw_diff));
  }

}
