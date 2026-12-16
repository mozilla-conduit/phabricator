<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class PhabricatorCodeNavConfigOptions
  extends PhabricatorApplicationConfigOptions {

  public function getName() {
    return pht('Code Navigation');
  }

  public function getDescription() {
    return pht('Configure symbol information in diffs.');
  }

  public function getIcon() {
    return 'fa-code';
  }

  public function getGroup() {
    return 'apps';
  }

  public function getOptions() {
    return array(
      $this->newOption(
        'codenav.analysis-repositories',
        'list<string>',
        array())
        ->setDescription(
          pht(
            'Repositories whose diffs are analyzed when they are uploaded, '.
            'to show where symbols are introduced, changed and used across '.
            'a stack. Repositories are identified by PHID, callsign or '.
            'short name. With an empty list, no diffs are analyzed.')),
      $this->newOption(
        'codenav.analyzer-path',
        'string',
        'codenav-analyzer')
        ->setDescription(
          pht(
            'Path of the "codenav-analyzer" binary, or its name if it is on '.
            'the PATH of the daemons. Only daemons run it.')),
    );
  }
}
