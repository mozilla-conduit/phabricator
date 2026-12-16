<?php

final class PhabricatorPeopleBotController
  extends PhabricatorPeopleController {

  public function handleRequest(AphrontRequest $request) {
    $viewer = $this->getViewer();
    $id = $request->getURIData('id');

    $user = id(new PhabricatorPeopleQuery())
      ->setViewer($viewer)
      ->withIDs(array($id))
      ->executeOne();
    if (!$user) {
      return new Aphront404Response();
    }

    $done_uri = $this->getApplicationURI("manage/{$id}/");

    $validation_exception = null;
    if ($request->isFormOrHisecPost()) {
      $xactions = array();
      $xactions[] = id(new PhabricatorUserTransaction())
        ->setTransactionType(
          PhabricatorUserSystemAgentTransaction::TRANSACTIONTYPE)
        ->setNewValue(!$user->getIsSystemAgent());

      $editor = id(new PhabricatorUserTransactionEditor())
        ->setActor($viewer)
        ->setContentSourceFromRequest($request)
        ->setContinueOnMissingFields(true)
        ->setCancelURI($done_uri);

      try {
        $editor->applyTransactions($user, $xactions);
        return id(new AphrontRedirectResponse())->setURI($done_uri);
      } catch (PhabricatorApplicationTransactionValidationException $ex) {
        $validation_exception = $ex;
      }
    }

    $username = phutil_tag('strong', array(), $user->getUsername());

    $dialog = $this->newDialog()
      ->setValidationException($validation_exception)
      ->addCancelButton($done_uri);

    if ($user->getIsSystemAgent()) {
      $dialog
        ->setTitle(pht('Mark as Not a Bot?'))
        ->setShortTitle(pht('Remove Bot'))
        ->appendParagraph(
          pht(
            'Mark %s as a normal user rather than a bot? They will be able '.
            'to log in to the web UI, receive email, and be subscribed to '.
            'objects automatically.',
            $username))
        ->appendParagraph(
          pht(
            'Their API tokens, SSH keys and passwords will be revoked, so '.
            'anything using them will stop working until new ones are '.
            'created.'))
        ->addSubmitButton(pht('Remove Bot'));
    } else {
      $dialog
        ->setTitle(pht('Mark as Bot?'))
        ->setShortTitle(pht('Make Bot'))
        ->appendParagraph(
          pht(
            'Mark %s as a bot? Bots are automated accounts which use the API.',
            $username))
        ->appendList(
          array(
            pht('They will be logged out and can no longer log in to the '.
                'web UI. API tokens continue to work.'),
            pht('They will no longer receive email.'),
            pht('They will not be subscribed to objects automatically when '.
                'they act or are mentioned.'),
            pht('Only administrators can edit their profile and settings.'),
            pht('Administrators can manage their API tokens, SSH keys and '.
                'VCS password, including existing ones.'),
          ))
        ->addSubmitButton(pht('Make Bot'));
    }

    return $dialog;
  }

}
