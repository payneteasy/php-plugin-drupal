<?php

namespace Drupal\commerce_payneteasypayment\PluginForm\Onsite;

require __DIR__ . '/../../../vendor/autoload.php';

use Drupal\commerce_payment\PluginForm\PaymentMethodAddForm as BasePaymentMethodAddForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * The card form of the card gateway.
 *
 * The Form API token of Drupal protects forms of logged-in users only, and the
 * card of a guest checkout is sent with this form too. The form carries a token
 * of its own, kept in the session: card data without it is not used.
 */
class PaymentMethodAddForm extends BasePaymentMethodAddForm
{
    const CARD_TOKEN_SESSION = 'commerce_payneteasypayment_card_token';
    const CARD_TOKEN_FIELD = 'payneteasy_card_token';

    protected function buildCreditCardForm(array $element, FormStateInterface $form_state)
    {
        $element = parent::buildCreditCardForm($element, $form_state);
        $token = self::cardToken(TRUE);
        if ($token !== '') {
            // The value comes back with the form (#default_value, not #value)
            $element[self::CARD_TOKEN_FIELD] = [
                '#type' => 'hidden',
                '#default_value' => $token,
            ];
        }
        return $element;
    }

    protected function validateCreditCardForm(array &$element, FormStateInterface $form_state)
    {
        $values = $form_state->getValue($element['#parents']);
        $sent = is_array($values) && isset($values[self::CARD_TOKEN_FIELD]) && is_scalar($values[self::CARD_TOKEN_FIELD])
            ? (string) $values[self::CARD_TOKEN_FIELD] : '';
        $expected = self::cardToken(FALSE);
        if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
            // Not sent from the card form of this session: the card is not used
            $form_state->setError($element, t('The payment could not be started. Please try again later or choose another payment method.'));
            return;
        }
        parent::validateCreditCardForm($element, $form_state);
    }

    /**
     * The card form token of the session; a new one is made with $create. An
     * empty string when there is no session or no token.
     */
    private static function cardToken(bool $create): string
    {
        $request = \Drupal::request();
        if (!$request->hasSession()) {
            return '';
        }
        $session = $request->getSession();
        $token = $session->get(self::CARD_TOKEN_SESSION);
        if (is_string($token) && strlen($token) === 32) {
            return $token;
        }
        if (!$create) {
            return '';
        }
        $token = bin2hex(random_bytes(16));
        $session->set(self::CARD_TOKEN_SESSION, $token);
        return $token;
    }

}
