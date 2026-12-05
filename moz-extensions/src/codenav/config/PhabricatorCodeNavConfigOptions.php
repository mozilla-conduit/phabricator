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
        'codenav.searchfox-url',
        'string',
        'https://searchfox.org')
        ->setDescription(pht('Base URL of Searchfox.')),
      $this->newOption(
        'codenav.searchfox-trees',
        'wild',
        array(
          'MOZILLACENTRAL' => 'firefox-main',
          'COMMCENTRAL' => 'comm-central',
          'NSS' => 'nss',
        ))
        ->setDescription(
          pht(
            'Map of repositories to the Searchfox trees that index them. '.
            'Repositories are identified by PHID, callsign or short name. '.
            'Repositories that are not listed get no Searchfox links.')),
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
      $this->newOption(
        'codenav.searchfox-timeout',
        'int',
        5)
        ->setDescription(
          pht(
            'Timeout in seconds for Searchfox lookups, from 1 to 30. A '.
            'lookup that times out shows search links instead, and is not '.
            'retried for a minute. Searches for very common names like '.
            '"Init" can be slower than this.')),
    );
  }

  protected function didValidateOption(
    PhabricatorConfigOption $option,
    $value
  ) {
    switch ($option->getKey()) {
      case 'codenav.searchfox-url':
        self::validateSearchfoxURL($value);
        break;
      case 'codenav.searchfox-trees':
        self::validateSearchfoxTrees($value);
        break;
      case 'codenav.searchfox-timeout':
        if (!is_int($value) || $value < 1 || $value > 30) {
          throw new PhabricatorConfigValidationException(
            pht('The Searchfox timeout must be between 1 and 30 seconds.'));
        }
        break;
    }
  }

  private static function validateSearchfoxURL($value) {
    $uri = new PhutilURI((string)$value);
    if ($uri->getProtocol() !== 'https' || !strlen($uri->getDomain())) {
      throw new PhabricatorConfigValidationException(
        pht(
          'The Searchfox URL must be an "https://" URL, like '.
          '"https://searchfox.org".'));
    }
  }

  private static function validateSearchfoxTrees($value) {
    if (!is_array($value)) {
      throw new PhabricatorConfigValidationException(
        pht('Searchfox trees must be a map of repositories to trees.'));
    }

    foreach ($value as $repository => $tree) {
      if (!is_string($repository) || !phutil_nonempty_string($tree)) {
        throw new PhabricatorConfigValidationException(
          pht('Searchfox trees must be a map of repositories to trees.'));
      }
    }
  }
}
