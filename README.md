# OPMail

**Sends WordPress email through your own mail server.**

Web servers are often not trusted to send email, so password resets and form messages end up in spam or nowhere. OPMail sends them through the mailbox you already have.

Requires WordPress 6.4 and PHP 7.4, or newer. Tested up to WordPress 7.2. Part of OpenPlugWP: open source WordPress plugins, written from scratch.

![The Email page: whether email leaves the site, and the list of the messages](.github/screenshot.png)

## What it does

- Starts by asking your address: the server is found from it, the password is checked, and a test message proves that it works.
- Sends every WordPress email through SMTP, with TLS or SSL. The servers of the most common mail providers are ready; any other works too.
- Microsoft 365 and Outlook.com without a password: you sign in on their page, with an application of your own. A guide shows how to make it.
- A second account: it sends when the first one does not take a message, or for the messages of another address.
- When a message does not leave, says why and what to do in plain words, with the answer of the server one click away. When email works again, sends what was waiting.
- Tells you when email stops, on the Dashboard, in Site Health and, if you like, in your chat: Slack, Discord, Telegram or any address of yours. Once a day it also tries to log in, without sending anything.
- Checks the records of your domain that keep messages out of spam: SPF, DMARC and, for the providers it knows, DKIM. What is missing is ready to copy.
- Keeps a list of sent and failed messages, with the plugin each came from and how the last 30 days went, and deletes it after the days you choose.
- Sends a message again from the list, also to another address, if you chose to keep the text of the messages. With its attachments, if you keep those too.
- Sends in the background, if you like: visitors don't wait, and when the server is busy the message is tried again up to four times. Messages to log in never wait.
- Lets you turn off the messages of WordPress nobody reads. Those to log in, and what went wrong, always leave.
- A report every week or month, with the graph of the last 30 days, for you or your client.
- Test mode, for copies of a site: messages are written in the list, and customers get nothing.

## Your password

It is stored encrypted with the keys of your site, never shown again, and deleted when you change the server. To keep it out of the database, define `OPENPLUG_MAIL_PASSWORD` in wp-config.php, together with `OPENPLUG_MAIL_HOST`, `OPENPLUG_MAIL_PORT` and `OPENPLUG_MAIL_ENCRYPTION`. If only the password is there, who can change the settings could send it to another server. Every other setting has its own constant too, such as `OPENPLUG_MAIL_USER` or `OPENPLUG_MAIL_HOLD`.

## Install

Clone the repository into the plugins folder of your site, then activate OPMail from the Plugins page:

```
git clone https://github.com/openplugwp/openplug-mail.git wp-content/plugins/openplug-mail
```

Without git: **Code → Download ZIP**, unzip it, rename the folder to `openplug-mail` and copy it to `wp-content/plugins`.

## First steps

1. Go to **OpenPlugWP → Email** and write the address your site should write from.
2. Enter its password. The server is filled in; if it was not found, your provider lists it under SMTP.
3. Send yourself a message.
4. In the **Test** tab, check the records of your domain.

## Your data

- A log with recipient, subject, date and result. Deleted after 30 days, or the time you set. It never holds more than the last 100,000 messages. The text is kept only if you ask for it, in test mode, or for messages that did not leave, until they do. Messages with a password, a code to log in or a link to choose a new password are left out when they can be recognized. The log is part of the WordPress tools that export and erase personal data.
- Attachments, only if you ask for it, or for messages that did not leave yet. They are in a folder of the uploads with a random name, closed where the server allows it, and go away with their message.
- With sending in the background, the messages that wait, with their text, until they leave.
- Your mail passwords, the permission of Microsoft, and the address of your chat, encrypted with the keys of your site.
- One database table and a few options.
- It contacts only the mail servers you enter, Microsoft if you sign in with it, the DNS when you set it up or check your domain, and your chat if you turn that on. The message to the chat has the name of the site, what is wrong and a link: never who a message was for, nor what it said.
- In a network, only who runs the network can change the server and read the log.
- Deleting the plugin removes all of this, and WordPress sends email as it did before.
- The copy from openplugwp.com asks our site for the list of the new versions, when WordPress looks for its own. The list is the same for everybody: the question does not say which site asks, nor which plugins it has. `add_filter( 'openplug_updates', '__return_false' );` turns it off.

## What it leaves out

- Sign-in with Google: Gmail works with an app password, and the page shows how to make one.
- With Microsoft, messages with more than about 2 MB of attachments: its service does not take them.
- Plugins that send with a service of their own, without the email of WordPress, are not seen: they don't pass through your server, the log or the test mode.
- Newsletters, and counting who opens a message.

## For developers

- What the plugin can do is described for programs and AI too: `GET /wp-json/openplug/v1/actions` lists every action with what it needs, `POST /wp-json/openplug/v1/actions/openplug-mail/{action}` does it. With WP-CLI: `wp openplug actions --user=<login>`. From WordPress 6.9 they are also abilities. Always with the permissions of who is signed in.
- `openplug_mail_log_row` filters a row before it is saved in the log.
- `openplug_mail_mx_records` provides the servers that receive the email of a domain, in the same way.
- `openplug_mail_txt_records` provides the TXT records of a name, instead of asking the DNS.

## Tests

They need Node 22, WP-CLI and a throwaway WordPress with only this plugin active, user and password `admin`. **Never run them on a real site**: they change content, and at the end they delete the plugin. The mail server is part of them, and delivers nothing.

```
SITE_URL=http://localhost:8080 SITE_PATH=/path/to/wordpress WP=wp node tests/test.mjs
```

## Contributing

Issues and pull requests are welcome, in English. For a new feature, open an issue first: every plugin does one job, and stays small on purpose.

Some files are the same in every OpenPlugWP plugin and are not changed here: `includes/suite.php`, `includes/actions.php`, `includes/settings.php`, `includes/settings.css`, `includes/settings.js`, `includes/leave.php`, `includes/table.php`, `includes/progress.js` (where present) and `tests/lib.mjs`.

What changed in each version is in the changelog of [readme.txt](readme.txt).

## License

[GPL-2.0-or-later](LICENSE)
