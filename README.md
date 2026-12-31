# Keyholder

Keyholder takes bookings for things a group shares, such as a hall, a court or a holiday house. Members ask for a time, and an approver says yes or no.

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Sign in with an emailed code](#sign-in-with-an-emailed-code)
- [Sign in with Facebook](#sign-in-with-facebook)
- [Names](#names)
- [Members only](#members-only)
- [Druxt](#druxt)
- [JSON:API](#jsonapi)
- [Contributing](#contributing)
- [Maintainers](#maintainers)

## Features

- Book by the hour, day or night, with opening hours, capacity, notice, and shortest and longest bookings.
- Group things together, such as the rooms of a lodge. Each room uses the lodge's rules unless it has its own. Groups are one level deep.
- Confirm bookings at once, or send them to an approver. Accepting one declines the requests it clashes with.
- Limit how much each member books in a week, month, year or season.
- Choose the days a stay starts and ends, or book in blocks such as whole weeks.
- Add seasons, such as school holidays, with their own rules each year.
- Take turns at a season, moving on one member each year, until it opens to everyone.
- Show approvers how much of each past season a member had.
- Close a thing for repairs, with a reason.
- Give guests steps for arriving and leaving, such as turning off the gas. They tick each one off, and get a reminder if they leave an important one.
- Show everybody when a thing is free, but never who booked it.
- Hide everything until somebody signs in, for a private place such as a family holiday house.
- Let members sign in with Facebook, or with a code sent to their email address, if you want that.
- Show members by name instead of username, if you want that.
- Show who a member is only to approvers, and to the members who take turns with them. Members can see who approves.

A frontend provides the calendar and booking form, through JSON:API. The base recipe sets up the content types and roles, and the Druxt recipe adds what a [Druxt](https://druxtjs.org) site needs.

## Requirements

Drupal 11.4 or later, and [Office Hours](https://www.drupal.org/project/office_hours).

## Installation

Install it as you would any contributed Drupal module. See [Installing modules](https://www.drupal.org/docs/extending-drupal/installing-modules).

Then apply the base recipe from the web root:

```bash
php core/scripts/drupal recipe modules/contrib/keyholder/recipes/keyholder_base
```

It adds the thing, booking, closure and season content types, adds the Member and Approver roles, and lets JSON:API accept changes. It adds no content or accounts.

To try Keyholder with sample content, apply the demo recipe to a new site instead:

```bash
composer require drupal/realname
php core/scripts/drupal recipe modules/contrib/keyholder/recipes/keyholder_demo
```

It adds the made-up Quillbrook Community Club. Sign in as `imogen`, a member, or `petra`, an approver. The password is `quillbrook`.

**Never apply the demo to a real site.** Every account has that password, and the clock stays at 9 February 2027.

## Sign in with an emailed code

Members can sign in with a short code from an email instead of a password. This is optional, and passwords still work.

```bash
composer require drupal/magic_code drupal/verification:^2.0@RC
php core/scripts/drupal recipe modules/contrib/keyholder/recipes/keyholder_email_code
```

The login page then links to `/user/login/code`. A code works once, for 30 minutes. The page never says whether an email address has an account.

Anybody who can read a member's email can sign in as them. So accounts with special permissions, such as administrators, still need their password.

A decoupled site sends `{"mail": "wren@example.com"}` to `/user/login/code?_format=json`, then `{"name": "wren@example.com", "pass": "2CV-UGB"}` to `/user/login/code/check?_format=json`. The second answer is the same as from Drupal's own JSON login.

## Sign in with Facebook

Members can sign in with Facebook. This is optional, and passwords still work.

```bash
composer require drupal/social_auth_facebook
php core/scripts/drupal recipe modules/contrib/keyholder/recipes/keyholder_facebook
```

You need your own app from [Meta for Developers](https://developers.facebook.com/apps). Give it this redirect address: `https://example.com/user/login/facebook/callback`. Then add the app's ID, a placeholder for the secret, and the Graph API version at `/admin/config/social-api/social-auth/facebook`. The login page links to Facebook once all three are set. Put the real secret only in `settings.php`, as what is in the form ends up in exported configuration:

```php
$config['social_auth_facebook.settings']['client_secret'] = getenv('FACEBOOK_SECRET');
```

If the email address already has an account here, the member logs in once to link the two. New people wait for an administrator to approve them, and then need the Member role.

A decoupled site starts at `/oauth/authorize/facebook`, with the same parameters as `/oauth/authorize`.

## Names

Members can give a name to show instead of their username. This is optional.

```bash
composer require drupal/realname
php core/scripts/drupal recipe modules/contrib/keyholder/recipes/keyholder_names
```

Each account then has a Name field. Without a name, the username still shows.

## Members only

A private place can hide everything until somebody signs in: the things to book, their calendars, their pictures and who the members are. This is optional. Apply it after the Druxt recipe, if you use both.

```bash
php core/scripts/drupal recipe modules/contrib/keyholder/recipes/keyholder_members_only
```

New accounts then wait for an administrator to approve them. New pictures are private files, so set `file_private_path` in `settings.php` first. Pictures you added earlier stay public until you add them again, and the status report says if there are any.

To open the site again, set `members_only` in `keyholder.settings` to `false`.

## Druxt

Download the modules the Druxt recipe uses, then apply it. It includes the base recipe.

```bash
composer require drupal/druxt drupal/logout_token drupal/pathauto drupal/simple_oauth drupal/simple_oauth_revoke
php core/scripts/drupal recipe modules/contrib/keyholder/recipes/keyholder_druxt
drush simple-oauth:generate-keys ../keys
```

It gives every thing an address and a picture, makes a list of things the front page, adds a main menu, and lets members sign in and out through Drupal. If you already have things, give them addresses at `/admin/config/search/path/update_bulk`.

Save the two key paths at `/admin/config/people/simple_oauth`. Then edit the _Keyholder Druxt site_ consumer at `/admin/config/services/consumer`, and set its redirect URI to your site's address, ending in `/callback`.

Booking mails link to Drupal. To link to your own site, set `booking_url` in `keyholder.settings`, with `{uuid}` or `{id}` where the booking's id goes:

```bash
drush config:set keyholder.settings booking_url 'https://example.com/booking/{uuid}'
```

## JSON:API

Things, bookings, closures and seasons are ordinary resources. Times are local to the group: `YYYY-MM-DDTHH:MM` by the hour, `YYYY-MM-DD` by the day or night. The end is the moment after the booking, so a stay ends on the day the guests leave.

To decide on a booking, change only `keyholder_state`, to `confirmed`, `declined` or `cancelled`. Declining, or cancelling somebody else's booking, also needs `keyholder_reason`.

Approvers also get `member_history` on a booking: the member's share of each recent season at that place.

A confirmed booking has `steps`, from 7 days before it starts to 7 days after it ends. Only its member, approvers and administrators can read them, so a step can hold a key code. Set `steps_days` in `keyholder.settings` to change the number of days.

To tick steps off, send the `step` key of each one that is done:

```json
{"keyholder_ticks": [{"step": "3f1c0a9be2d47c58"}]}
```

The reminder is sent when cron runs.

A refused booking returns one error for each broken rule:

```json
{"status": "422", "code": "too_long", "meta": {"max": 2, "unit": "hour"}}
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for building a site, checking coding standards and running the tests.

## Maintainers

- Stuart Clark ([deciphered](https://www.drupal.org/u/deciphered))
