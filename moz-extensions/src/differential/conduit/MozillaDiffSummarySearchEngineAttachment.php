<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class MozillaDiffSummarySearchEngineAttachment
  extends PhabricatorSearchEngineAttachment {

  public function getAttachmentName() {
    return pht('Diff Summary');
  }

  public function getAttachmentDescription() {
    return pht(
      'Get the distinct author and repository PHIDs of all the diffs of each '.
      'revision. A diff without a repository gives a null repository PHID.');
  }

  public function loadAttachmentData(array $objects, $spec) {
    $diff_table = new DifferentialDiff();
    $rows = queryfx_all(
      $diff_table->establishConnection('r'),
      'SELECT DISTINCT revisionID, authorPHID, repositoryPHID FROM %T
        WHERE revisionID IN (%Ld)',
      $diff_table->getTableName(),
      mpull($objects, 'getID'));

    return igroup($rows, 'revisionID');
  }

  public function getAttachmentForObject($object, $data, $spec) {
    $rows = idx($data, $object->getID(), array());

    $author_phids = array();
    $repository_phids = array();
    foreach ($rows as $row) {
      $author_phids[] = $row['authorPHID'];
      $repository_phids[] = $row['repositoryPHID'];
    }

    return array(
      'authorPHIDs' => array_values(array_unique($author_phids, SORT_REGULAR)),
      'repositoryPHIDs' => array_values(
        array_unique($repository_phids, SORT_REGULAR)),
    );
  }

}
