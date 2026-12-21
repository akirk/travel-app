# Travel App

- Contributors: akirk
- Tags: itinerary, trip-planner, wpapps
- Requires at least: 6.0
- Requires PHP: 7.4
- Tested up to: 7.2
- Stable tag: 1.2.1
- License: GPL-2.0-or-later
- License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn booking confirmations into day-by-day travel itineraries you can follow, map, share and journal, all kept privately on your own site.

## Description

Travel App is a [WP App](https://wpapps.kirk.at/), an app for WordPress with the primary focus of being
used by yourself, or your family or social group. It can only be accessed logged-in
and adds a menu entry to the Masterbar to be reached.

Travel App is a private travel organizer that allows you to organize travel itineraries
as timelines. You can paste booking confirmations, calendar exports and itinerary notes,
and Travel App turns them into a structured trip: flights, lodging, trains, rental cars,
activities and anything else you want to keep track of.

There are lots of other small features:
- map view (with Open Street Map),
- journal entries per day,
- you can share your trip with a link,
- follow friends’ shared trips from your dashboard, including trips on other sites,
- subscribe to your trips in your Calendar,
- access your trips (including reservation files) offline, and
- delegate another user on your site to create or edit trips on your behalf.

As every WP App, Travel App comes with support for the Abilities API by providing all
the abilities necessary to use the app with an AI.

If WordPress has AI Connectors configured, it will use them to better parse your pasted
booking confirmations.

## Installation

1. Upload the `travel-app` directory to the `/wp-content/plugins/` directory
1. Activate the plugin through the 'Plugins' menu in WordPress
1. Open `/travel-app/` on your site

## Frequently Asked Questions

### Do I need an AI service to use this?

No. ICS calendar files are parsed locally, and free-form text falls back to a
built-in parser when no AI connector is configured. An AI connector makes
importing messy confirmation e-mails better, it is not required.

### Does the plugin create custom database tables?

No. Trips are taxonomy terms, itinerary items and journal entries are custom
post types, and the rest is post meta and options.

### Who can see my trips?

Only you, unless you say otherwise. Trips are private to their owner; the app
requires a logged-in user. Share links are created explicitly per trip and can
be removed again, and users you delegate to have to be granted the capability
you pick.

### Can I see my itinerary in my calendar app?

Yes. Each trip can be subscribed to as an ICS feed, and there is a feed covering
all of your trips at once.

### Does it work without a connection?

Yes. Travel App is a Progressive Web App: the timeline is cached for offline use
and changes you make offline are queued and synced when you are back online.

### Where is the map data from?

The map uses OpenStreetMap tiles and OpenStreetMap's Nominatim geocoder, called
from your browser. Looked-up coordinates are cached with each itinerary item on your site so repeat
visits do not query it again.

## Screenshots

1. The Travel App dashboard, showing upcoming and past trips alongside the import panel.
2. The trip list on a phone: the trips coming up with their dates and lengths, and the finished ones by year below.
3. A trip's day-by-day timeline, with lodging coverage and itinerary items grouped by day.

## Changelog

### 1.2.1

- Store cached map coordinates with individual itinerary entries and ignore stale
  coordinates when a location changes.

### 1.2.0

- Embed interactive route maps in shared trip pages and HTML downloads.
- Improve shared trip previews, preserve the selected theme, and add a calendar
  subscription link and optional Travel App credit.
- Make Command Ledger the default theme.
- Add settings for trip menu visibility, title formats and upcoming trip ordering.
- Show the next trip in a My Apps widget.
- Add current and upcoming trip filters to the list ability.
- Improve hotel check-in placement and hide check-in times and traveller labels
  on shared pages.
- Fix trip item editing, cached trip dates and shared trip cache refresh.

### 1.1.0

- Add the Command Ledger theme and a WebMCP-enabled Add Item form.
- Improve offline status feedback, cache timeline assets, and prevent duplicate
  changes when queued edits sync after reconnecting.
- Add delegated trip creation and editing, with faster trip summaries and user lookup.
- Publish travel journal entries as blog post drafts and subscribe to all trips
  in one calendar feed.
- Add route playback, cached geocoding and a map link from the trip timeline.
- Import shared booking confirmations through the PWA Web Share Target and
  improve import review and itinerary editing.
- Add a create-travel-plan ability and improve AI provider detection.
- Fix shared timeline pages and styles in self-contained HTML exports.
- Improve privacy, access checks and WordPress.org review compliance; bundle
  Leaflet locally.
- Update Playground demos, plugin icons, screenshots and documentation.

### 1.0.0

- Import itineraries from ICS calendar files, pasted booking confirmations and
  short one-line notes, with an AI-assisted parser and a local fallback.
- Day-by-day trip timeline with now/next highlighting and per-item edit pages.
- Route map with cached geocoding, ambiguous-place picking and route playback.
- Travel journal entries per day, publishable as blog post drafts.
- Share links, per-trip and all-trips ICS feeds, and self-contained HTML export.
- Progressive Web App with offline caching, background sync and Web Share Target.
- WordPress Abilities for the AI Assistant plugin.
- Delegated trip editing for other users on the site.

## Development

You find the source at [https://github.com/akirk/travel-app](https://github.com/akirk/travel-app)

## Following friends’ trips

On a shared trip, choose **Follow in your Travel App**, enter your WordPress site
address, and confirm on your own site (signing in there if needed). Travel App
discovers the destination, including WordPress subdirectory installations. Use
your site’s final address, without redirects. Both sites need a version supporting
following. No account on the traveller’s site is needed.

Alternatively, open **Following** in your Travel App menu and choose **Add to
Blummy**. Run **Follow trip in Travel App** in Blummy on a shared trip to open the
same confirmation on your site. You can also paste a shared trip link directly
on the Following page, where all followed trips can be refreshed or unfollowed.

The dashboard shows **Friends travelling now** only while a followed trip is
ongoing. Upcoming and completed trips remain on the Following page. Your private
list keeps trip titles and dates and checks up to two summaries per dashboard or
Following page visit when they are older than 15 minutes. Open a trip to see its
current shared timeline and map on the original site.

Following subscribes to this trip only, using the existing share link’s access.
It does not expose private journals or add editing access. Revoking the link
stops future access; previously viewed information cannot be recalled. Follow
up to 20 trips. Both sites must be reachable through WordPress’s safe HTTP client
(private network destinations are blocked).
