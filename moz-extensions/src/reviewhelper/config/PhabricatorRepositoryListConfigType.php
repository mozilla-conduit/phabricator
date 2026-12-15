<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Config type with a searchable repository selector.
 */
final class PhabricatorRepositoryListConfigType
extends PhabricatorPHIDListConfigType {

  protected function getControlLabel(): string {
    return pht('Repositories');
  }

  protected function newDatasource(): PhabricatorTypeaheadDatasource {
    return new DiffusionRepositoryDatasource();
  }

}
