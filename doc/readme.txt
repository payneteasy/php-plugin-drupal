Installation of the PaynetEasy payment module for Drupal Commerce

1. Log in to the server over FTP and copy the folder with the module to the folder site_folder/modules.
   When updating, replace the old folder completely and do not keep a second copy of the module
   beside it.

2. Log in to the administration panel of the site and go to the section Extend. Tick the box next to
   Payneteasy Payment Plugin (package Payneteasy), then click the Install button. When updating an
   installed module, run the database update instead (open /update.php, or run drush updatedb) and then
   clear the site cache: Configuration, then Performance, then Clear all caches.

3. Go to the section Commerce, then Configuration, then Payment gateways. On the page that opens, click
   the button Add payment gateway. For the Direct payment method choose
   PaynetEasy (On-site - Direct method); for the Form payment method choose
   PaynetEasy (Off-site - Form method). Then fill in all the settings.

4. Set a private file path for the site (file_private_path in settings.php). The module writes its
   error log to the folder payneteasy of that path; without it errors are written only to the
   Drupal log (Reports, then Recent log messages).

5. The control key is stored in the gateway configuration and goes into a configuration export. To keep
   it out of the export, set it in settings.php:
   $config['commerce_payment.commerce_payment_gateway.<gateway id>']['configuration']['control_key'] = 'KEY';

6. The Direct payment method (On-site) charges the card when the customer submits the card details,
   which Drupal Commerce does in the Payment information pane. To charge the card right before the
   order is placed, move the Payment information pane to the Review step of the checkout flow
   (Commerce, then Configuration, then Checkout flows).
