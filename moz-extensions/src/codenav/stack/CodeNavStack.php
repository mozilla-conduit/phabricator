<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Loads the stack around a revision and the stored analysis of its diffs.
 *
 * The revisions below are the chain the merge conflict check uses (see
 * @{class:RevisionMergeConflictStackQuery}): the open revisions that must
 * land first, nearest last. The revisions above are walked here, since
 * their distance matters: anything stacked on this revision, directly or
 * not. Sibling branches are never part of it.
 *
 * Only revisions the viewer can see are loaded, and a revision the viewer
 * can't see ends the walk in that direction.
 */
final class CodeNavStack extends Phobject {

  const MAX_DEPTH = 25;

  /**
   * @param DifferentialRevision $revision The revision being viewed.
   * @param DifferentialDiff $diff The diff of it being viewed. The other
   *   revisions use their active diff.
   * @return CodeNavStackResolver
   */
  public static function newResolver(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    DifferentialDiff $diff
  ) {
    $depths = array($revision->getPHID() => 0);
    $revisions = array($revision->getPHID() => $revision);

    try {
      $chain = id(new RevisionMergeConflictStackQuery())
        ->setViewer($viewer)
        ->setRevision($revision)
        ->loadAncestorChain();
    } catch (RevisionMergeConflictReasonException $ex) {
      // E.g. a parent the viewer can't see, or several open parents. Show
      // what this revision and the ones above it do.
      $chain = array($revision);
    }
    $chain = array_slice($chain, max(0, count($chain) - 1 - self::MAX_DEPTH));
    $position = count($chain) - 1;
    foreach ($chain as $index => $ancestor) {
      if ($ancestor->getPHID() === $revision->getPHID()) {
        continue;
      }
      $depths[$ancestor->getPHID()] = $index - $position;
      $revisions[$ancestor->getPHID()] = $ancestor;
    }

    foreach (self::loadDescendants($viewer, $revision) as $phid => $info) {
      list($descendant, $depth) = $info;
      $depths[$phid] = $depth;
      $revisions[$phid] = $descendant;
    }

    // The other revisions' active diffs.
    $diffs = array($revision->getPHID() => $diff);
    $others = array_diff_key($revisions, array($revision->getPHID() => true));
    if ($others) {
      $loaded = id(new DifferentialRevisionQuery())
        ->setViewer($viewer)
        ->withPHIDs(array_keys($others))
        ->needActiveDiffs(true)
        ->execute();
      foreach ($loaded as $other) {
        if ($other->getActiveDiff()) {
          $diffs[$other->getPHID()] = $other->getActiveDiff();
        }
      }
    }

    $summaries = CodeNavAnalysisStorage::loadSummaries(
      mpull($diffs, 'getID'));

    $parts = array();
    $missing = array();
    foreach ($diffs as $phid => $part_diff) {
      $part_revision = $revisions[$phid];
      $summary = idx($summaries, (int)$part_diff->getID());
      if (!$summary) {
        $missing[] = (int)$part_diff->getID();
      }
      $parts[] = array(
        'revisionID' => (int)$part_revision->getID(),
        'monogram' => $part_revision->getMonogram(),
        'title' => $part_revision->getTitle(),
        'diffID' => (int)$part_diff->getID(),
        'depth' => $depths[$phid],
        'summary' => $summary,
      );
    }

    // Diffs uploaded before analysis was turned on, or analyzed in an
    // older format.
    $repository = CodeNavContext::loadRepository($viewer, $revision);
    if (CodeNavAnalyzeDiffWorker::isEnabledForRepository($repository)) {
      CodeNavAnalyzeDiffWorker::queueMissing($missing);
    }

    return new CodeNavStackResolver($parts);
  }

  /**
   * Open revisions stacked on a revision, with their distance from it.
   *
   * @return map<string, pair<DifferentialRevision, int>>
   */
  private static function loadDescendants(
    PhabricatorUser $viewer,
    DifferentialRevision $revision
  ) {
    $edge_type = DifferentialRevisionDependedOnByRevisionEdgeType::EDGECONST;
    $seen = array($revision->getPHID() => true);
    $found = array();
    $frontier = array($revision->getPHID());

    for ($depth = 1; $frontier && $depth <= self::MAX_DEPTH; $depth++) {
      $edges = id(new PhabricatorEdgeQuery())
        ->withSourcePHIDs($frontier)
        ->withEdgeTypes(array($edge_type))
        ->execute();

      $next = array();
      foreach ($edges as $source_edges) {
        foreach (array_keys(idx($source_edges, $edge_type, array())) as $phid) {
          if (!isset($seen[$phid])) {
            $seen[$phid] = true;
            $next[] = $phid;
          }
        }
      }
      if (!$next) {
        break;
      }

      $children = id(new DifferentialRevisionQuery())
        ->setViewer($viewer)
        ->withPHIDs($next)
        ->execute();
      $frontier = array();
      foreach ($children as $child) {
        // A closed revision above isn't part of what is being reviewed.
        if ($child->isClosed()) {
          continue;
        }
        $found[$child->getPHID()] = array($child, $depth);
        $frontier[] = $child->getPHID();
      }
    }

    return $found;
  }
}
