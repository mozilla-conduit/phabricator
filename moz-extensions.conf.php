<?php

return array(
  'load-libraries' => array(
    'moz-extensions' => '/app/moz-extensions/src/',
  ),
  'events.listeners' => array(
    'CodeNavEventListener',
    'LandoLinkEventListener',
    'NewChangesLinkEventListener',
    'RiskAnalyzerEventListener',
    'ReviewHelperEventListener',
    'TestingPolicyEventListener',
  )
);
