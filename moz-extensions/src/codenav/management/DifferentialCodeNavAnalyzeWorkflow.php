<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Analyzes diffs for code navigation from the command line.
 *
 * Diffs are normally analyzed when they are attached to a revision, or when
 * a revision whose diffs have no analysis is viewed. This backfills open
 * revisions, and re-analyzes one while testing.
 */
final class DifferentialCodeNavAnalyzeWorkflow
  extends PhabricatorDifferentialManagementWorkflow {

  protected function didConstruct() {
    $this
      ->setName('codenav-analyze')
      ->setExamples(
        "**codenav-analyze** --revision __D123__\n".
        "**codenav-analyze** --all --repository __rREPO__ --background")
      ->setSynopsis(
        pht(
          'Analyze the active diffs of revisions for code navigation. '.
          'Diffs that already have an analysis in the current format are '.
          'left alone unless "--force" is given.'))
      ->setArguments(
        array(
          array(
            'name' => 'revision',
            'param' => 'revision',
            'repeat' => true,
            'help' => pht('Revision to analyze. May be repeated.'),
          ),
          array(
            'name' => 'all',
            'help' => pht('Analyze every open revision.'),
          ),
          array(
            'name' => 'repository',
            'param' => 'repository',
            'help' => pht('With "--all", limit to one repository.'),
          ),
          array(
            'name' => 'force',
            'help' => pht('Analyze again even if an analysis exists.'),
          ),
          array(
            'name' => 'background',
            'help' => pht(
              'Queue the analyses for the taskmaster instead of running '.
              'them in this process.'),
          ),
        ));
  }

  public function execute(PhutilArgumentParser $args) {
    $viewer = $this->getViewer();

    if (!PhabricatorEnv::getEnvConfig('codenav.analysis-repositories')) {
      throw new PhutilArgumentUsageException(
        pht(
          'No repositories are configured for code navigation analysis. '.
          'Select them in the "%s" setting.',
          'codenav.analysis-repositories'));
    }

    $revisions = $this->loadRevisions($args);
    if (!$revisions) {
      throw new PhutilArgumentUsageException(
        pht('No revisions matched the arguments.'));
    }

    $is_background = $args->getArg('background');
    if (!$is_background) {
      PhabricatorWorker::setRunAllTasksInProcess(true);
    }

    $force = (bool)$args->getArg('force');
    foreach ($revisions as $revision) {
      $diff = $revision->getActiveDiff();
      if (!$diff) {
        continue;
      }
      $repository = CodeNavContext::loadRepository($viewer, $revision);
      if (!CodeNavAnalyzeDiffWorker::isEnabledForRepository($repository)) {
        echo tsprintf(
          "    %s %s\n",
          $revision->getMonogram(),
          pht('(repository not enabled, skipped)'));
        continue;
      }

      CodeNavAnalyzeDiffWorker::queueDiff($diff->getID(), $force);

      if (!$is_background) {
        $summaries = CodeNavAnalysisStorage::loadSummaries(
          array($diff->getID()));
        $summary = idx($summaries, $diff->getID());
        echo tsprintf(
          "    %s %s: %s\n",
          $revision->getMonogram(),
          pht('Diff %s', $diff->getID()),
          $summary ? $this->describe($summary) : pht('(no analysis stored)'));
      }
    }

    if ($is_background) {
      echo tsprintf("%s\n", pht('Queued analyses for the taskmaster.'));
    }
    return 0;
  }

  private function describe(CodeNavDiffSummary $summary) {
    $counts = array();
    foreach ($summary->getEvents() as $event) {
      $counts[$event['type']] = idx($counts, $event['type'], 0) + 1;
    }
    $parts = array();
    foreach ($counts as $type => $count) {
      $parts[] = $type.' '.$count;
    }
    $text = $summary->getStatus();
    if ($summary->getReason()) {
      $text .= ' ('.$summary->getReason().')';
    }
    if ($parts) {
      $text .= ', '.implode(', ', $parts);
    }
    return $text;
  }

  private function loadRevisions(PhutilArgumentParser $args) {
    $viewer = $this->getViewer();

    $identifiers = $args->getArg('revision');
    $is_all = $args->getArg('all');
    $repository_identifier = $args->getArg('repository');

    if ($identifiers && $is_all) {
      throw new PhutilArgumentUsageException(
        pht('Specify either "--revision" or "--all", not both.'));
    }
    if (!$identifiers && !$is_all) {
      throw new PhutilArgumentUsageException(
        pht('Specify revisions with "--revision", or use "--all".'));
    }

    $query = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->needActiveDiffs(true);

    // Named revisions may be closed; "--all" backfills open ones.
    if ($is_all) {
      $query->withIsOpen(true);
    }

    if ($identifiers) {
      $ids = array();
      foreach ($identifiers as $identifier) {
        $ids[] = (int)ltrim($identifier, 'dD');
      }
      $query->withIDs($ids);
    }

    if ($repository_identifier) {
      $repository = id(new PhabricatorRepositoryQuery())
        ->setViewer($viewer)
        ->withIdentifiers(array($repository_identifier))
        ->executeOne();
      if (!$repository) {
        throw new PhutilArgumentUsageException(
          pht('No repository "%s" exists.', $repository_identifier));
      }
      $query->withRepositoryPHIDs(array($repository->getPHID()));
    }

    return $query->execute();
  }
}
