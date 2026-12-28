=== OPMail ===
Contributors: openplugwp
Tags: smtp, email log, wp mail
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends WordPress email through your own mail server, with a test tool and a log.

== Description ==

Web servers are often not trusted to send email, so password resets and form messages end up in spam or nowhere. OPMail sends them through the mailbox you already have.

= Features =

* Starts by asking your address: the server is found from it, the password is checked, and a test message proves that it works.
* Sends every WordPress email through SMTP, with TLS or SSL. The servers of the most common mail providers are ready; any other works too.
* Microsoft 365 and Outlook.com without a password: you sign in on their page, with an application of your own. A guide shows how to make it.
* A second account: it sends when the first one does not take a message, or for the messages of another address.
* When a message does not leave, says why and what to do in plain words, with the answer of the server one click away. When email works again, sends what was waiting.
* Tells you when email stops, on the Dashboard, in Site Health and, if you like, in your chat: Slack, Discord, Telegram or any address of yours. Once a day it also tries to log in, without sending anything.
* Checks the records of your domain that keep messages out of spam: SPF, DMARC and, for the providers it knows, DKIM. What is missing is ready to copy.
* Keeps a list of sent and failed messages, with the plugin each came from and how the last 30 days went, and deletes it after the days you choose.
* Sends a message again from the list, if you chose to keep the text of the messages.
* Test mode, for copies of a site: messages are written in the list, and customers get nothing.

= Your password =

It is stored encrypted with the keys of your site, never shown again, and deleted when you change the server. To keep it out of the database, define `OPENPLUG_MAIL_PASSWORD` in wp-config.php, together with `OPENPLUG_MAIL_HOST`, `OPENPLUG_MAIL_PORT` and `OPENPLUG_MAIL_ENCRYPTION`. If only the password is there, who can change the settings could send it to another server. Every other setting has its own constant too, such as `OPENPLUG_MAIL_USER` or `OPENPLUG_MAIL_HOLD`.

= What it leaves out =

* Sign-in with Google: Gmail works with an app password, and the page shows how to make one.
* With Microsoft, messages with more than about 2 MB of attachments: its service does not take them.
* Attachments are not kept in the log, only their names. A message sent again leaves without them.
* Plugins that send with a service of their own, without the email of WordPress, are not seen: they don't pass through your server, the log or the test mode.
* Newsletters, and counting who opens a message.

= For developers =

* `openplug_mail_log_row` filters a row before it is saved in the log.
* `openplug_mail_mx_records` provides the servers that receive the email of a domain, in the same way.
* `openplug_mail_txt_records` provides the TXT records of a name, instead of asking the DNS.

== Frequently Asked Questions ==

= I moved the site and email stopped =

The password is encrypted with the security keys of the site. If they changed, or the server in wp-config.php did, OPMail tells you: enter the password again.

= What happens if I leave the server empty? =

WordPress sends email as it always did. The sender and the log still work.

== External services ==

None, until you choose them. Your email leaves through the server you write in the settings, and the DNS is asked about your domain when you set it up or check it.

* Microsoft (login.microsoftonline.com and graph.microsoft.com), if you choose "Sign in with Microsoft". It receives the ID and the secret of the application you made there, and every message the site sends, with its recipients and attachments. [Terms](https://www.microsoft.com/servicesagreement), [privacy](https://privacy.microsoft.com/privacystatement).
* Your chat, if you ask to be told there when email stops and when it works again. It receives the name of the site, what is wrong and a link, never who a message was for nor what it said. Slack: [terms](https://slack.com/terms-of-service), [privacy](https://slack.com/trust/privacy/privacy-policy). Discord: [terms](https://discord.com/terms), [privacy](https://discord.com/privacy). Telegram (api.telegram.org): [terms](https://telegram.org/tos), [privacy](https://telegram.org/privacy). Or an address of yours.

== Changelog ==

= 1.1.0 =
* From openplugwp.com: new versions show in Dashboard, Updates, and install with a click. Each one is signed, and one that is not ours is refused.

= 1.0.1 =
* Ready for the WordPress.org directory: the actions for AI tools are offered only where WordPress knows them.
* Its description lists the other services it can contact, what they receive and when.
* The description tells about the sign-in with Microsoft.

= 1.0.0 =
* First public version.
