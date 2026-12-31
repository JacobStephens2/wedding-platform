# Gift tracking

**Gift overview**: A read-only snapshot combining purchased registry items,
manually recorded gifts including cash, and House/Honeymoon fund contributions
into display rows and summary values for gift tracking. Read through
`Wedding\GiftOverviewReader` in `src/GiftOverviewReader.php` and projected by
`Wedding\GiftOverview` in `src/GiftOverview.php`. The Gift Manager renders it
in `public/admin-gifts.php`.

**Display source**: The gift's table classification: registry, offregistry, cash,
housefund, or honeymoonfund. It determines the badge, search aliases, sort group,
and mutually exclusive value subtotal.

**Mutation source**: The existing identifier used by editing and thank-you
actions: registry, offregistry, housefund, or honeymoonfund. Cash's display source
is cash, while its mutation source is offregistry.

**Admin Registry purchase**: The purchased flag, purchaser and message that
administrators manage on a registry item through the Registry manager and
Gift Manager. Making the item available again preserves its admin note and
independent Gift status stages. Implemented by
[`Wedding\AdminRegistryPurchases`](src/AdminRegistryPurchases.php).

**Gift status**: The independently tracked received, thank-you written, and
thank-you sent flags and their corresponding stage timestamps. Received applies
only to purchased registry items. Written and sent also apply to manually
recorded gifts, including cash, and House/Honeymoon fund contributions.
Implemented by `Wedding\GiftStatus` in `src/GiftStatus.php`; shared by the JSON
toggle action and the Gift Manager's fallback `POST` forms.

# Announcements

**Announcement composer** is the admin workflow for editing an Announcement,
managing drafts and Saved audiences, previewing recipients, and sending.
Implemented by `Wedding\AnnouncementComposer` in `src/AnnouncementComposer.php`.

**Announcement delivery**: Sending a personalized test message or sending to
the resolved recipients of an Announcement. A completed bulk send records its
delivery outcomes in Email history. Implemented by `Wedding\AnnouncementDelivery`
in `src/AnnouncementDelivery.php`.

**Announcement audiences**: The guest groups an Announcement can target from
guests with an email on file. Implemented by
`Wedding\AnnouncementAudiences` in `src/AnnouncementAudiences.php`. In sample
mode, an audience's guests come from the sample records, never the guests
table.

**Announcement audience selection**: The guest choices and custom recipients for
an Announcement. An unrestricted selection includes all matching guests, while
an explicit selection includes only checked guests and can include zero guests.

**Saved audience**: Reusable custom recipient text that an administrator can
prefill and edit in the Announcement composer.
