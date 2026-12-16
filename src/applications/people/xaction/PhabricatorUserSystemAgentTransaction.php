<?php

final class PhabricatorUserSystemAgentTransaction
  extends PhabricatorUserTransactionType {

  const TRANSACTIONTYPE = 'user.bot';

  public function generateOldValue($object) {
    return (bool)$object->getIsSystemAgent();
  }

  public function generateNewValue($object, $value) {
    return (bool)$value;
  }

  public function applyInternalEffects($object, $value) {
    $object->setIsSystemAgent((int)$value);
  }

  public function applyExternalEffects($object, $value) {
    if ($value) {
      // Bots can not load web sessions, but the sessions would work again if
      // the user was later marked as not a bot.
      id(new PhabricatorAuthSessionEngine())->terminateLoginSessions($object);
    } else {
      $this->revokeCredentials($object);
    }
  }

  /**
   * Revoke the API tokens, SSH keys and passwords of a user.
   *
   * Administrators can read and add a bot's credentials, so none of them may
   * keep working once the user is no longer a bot.
   */
  public function revokeCredentials(PhabricatorUser $user) {
    $revokers = array(
      new PhabricatorAuthConduitTokenRevoker(),
      new PhabricatorAuthSSHRevoker(),
      new PhabricatorAuthPasswordRevoker(),
    );

    foreach ($revokers as $revoker) {
      $revoker
        ->setViewer(PhabricatorUser::getOmnipotentUser())
        ->revokeCredentialsFrom($user);
    }
  }

  public function validateTransactions($object, array $xactions) {
    $user = $object;
    $actor = $this->getActor();

    $errors = array();
    foreach ($xactions as $xaction) {
      $old = $xaction->getOldValue();
      $new = $xaction->getNewValue();

      if ($old === $new) {
        continue;
      }

      if ($user->getPHID() === $actor->getPHID()) {
        $errors[] = $this->newInvalidError(
          pht('You can not change whether your own account is a bot.'),
          $xaction);
      }

      // Administrators can manage a bot's credentials, so marking an
      // administrator as a bot would let other administrators act as them.
      if ($new && $user->getIsAdmin()) {
        $errors[] = $this->newInvalidError(
          pht(
            'An administrator can not be marked as a bot. Remove them as an '.
            'administrator first.'),
          $xaction);
      }

      if ($new && $user->getIsMailingList()) {
        $errors[] = $this->newInvalidError(
          pht('A mailing list can not also be a bot.'),
          $xaction);
      }

      $is_admin = $actor->getIsAdmin();
      $is_omnipotent = $actor->isOmnipotent();

      if (!$is_admin && !$is_omnipotent) {
        $errors[] = $this->newInvalidError(
          pht(
            'You must be an administrator to change whether a user is '.
            'a bot.'),
          $xaction);
      }
    }

    return $errors;
  }

  public function getTitle() {
    $new = $this->getNewValue();
    if ($new) {
      return pht(
        '%s marked this user as a bot.',
        $this->renderAuthor());
    } else {
      return pht(
        '%s marked this user as not a bot.',
        $this->renderAuthor());
    }
  }

  public function getTitleForFeed() {
    $new = $this->getNewValue();
    if ($new) {
      return pht(
        '%s marked %s as a bot.',
        $this->renderAuthor(),
        $this->renderObject());
    } else {
      return pht(
        '%s marked %s as not a bot.',
        $this->renderAuthor(),
        $this->renderObject());
    }
  }

  public function getRequiredCapabilities(
    $object,
    PhabricatorApplicationTransaction $xaction) {

    // Like admin promotions, bot changes require admin permissions, which is
    // enforced by `validateTransactions()`.

    return null;
  }

  public function shouldTryMFA(
    $object,
    PhabricatorApplicationTransaction $xaction) {
    return true;
  }

}
