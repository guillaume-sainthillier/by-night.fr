---
paths:
    - 'src/Enum/Category.php'
    - 'tests/Enum/CategoryTest.php'
    - 'src/Enum/Audience.php'
    - 'src/Entity/Tag.php'
    - 'src/Entity/MergedTag.php'
    - 'src/Dto/TagDto.php'
    - 'src/Utils/TagName.php'
    - 'tests/Utils/TagNameTest.php'
    - 'src/EntityFactory/TagEntityFactory.php'
    - 'tests/EntityFactory/TagEntityFactoryTest.php'
    - 'src/Import/CategoryGuesser.php'
    - 'src/Import/EventCategoryResolver.php'
    - 'src/Import/EventCategorizer.php'
    - 'tests/Import/CategoryGuesserTest.php'
    - 'tests/Import/EventCategoryResolverTest.php'
    - 'src/Command/EventsCategorizeCommand.php'
    - 'src/Command/EventsClassifyAgendaTypesCommand.php'
    - 'src/Manager/TagRedirectManager.php'
    - 'src/Routing/CategorySlugRequirement.php'
    - 'src/SEO/TagPageIndexingPolicy.php'
    - 'src/Stats/UpcomingEventCounter.php'
---

# Tags and categories

Part of the event import pipeline (`event-import.md`, Entity Resolution).

- Tags (categories and themes): a new tag is named as `App\Utils\TagName::normalize()` shows it (`TagEntityFactory`: "hip hop...." is "Hip hop"; a single word of capitals is lowered, several are kept: "SAISON DU TNT"), while `TagDto` keeps the source's name, part of the event's stored fingerprint (`EventContentHasher`). Its spellings share `TagName::key()` (accents, case, punctuation, small words and plural aside: "Concerts" is "Concert"), the provider's key and `Tag::$matchKey`, so an import or a member naming "Concerts" takes the tag "Concert". An existing tag keeps its name. Names without a letter are refused (`TagName::isMeaningful()`); a merged tag's pages redirect to the kept one's (`MergedTag`, `TagRedirectManager`)
- Categories (`App\Enum\Category`): what an event is, 22 cases in the order the lists show them, each with its name, page name (`getLabel()`), slug, icon (an SVG of `assets/icons`), schema.org type and words. An enum, not an entity: the list moves a few times a year and every category is code anyway. A tag is mapped to the category of its events in the back office's tag page (`Tag::$category`, sorted by `Tag::$upcomingEvents`, counted nightly by `UpcomingEventCounter`; `Version20261204193443` mapped the plain names); an unmapped tag stays a theme. Its first five cases bear the slugs, labels and icons of the former agenda types (`CategoryTest`), and `Category::fromQuery()` reads their former values (`?type=show`). An event has both: `Event::$sourceCategory` (the source's name, a tag, column `category_id`, still "category" in its search document and what the tag pages, counts and public templates read) and `Event::$category` (the enum, column `category_slug`): a member's choice (the form's list, the spreadsheet's "Catégorie" column, which refuses any other name, `Category::fromName()`), else what its tags are mapped to (`App\Import\EventCategoryResolver`: the source category's tag, else most themes, the enum's order between equals), else what its words name (`App\Import\CategoryGuesser`: `Category::getKeywords()` as whole words in its name and type, twice, and in its tags' names, once; the venue is cut out of the name, the description is not read: it names venues and festivals). Imports set it on save, once every field is set; `app:events:categorize` (nightly after `count-upcoming` over the events to come, `--all` over every one) follows the back office's mapping changes (`App\Import\EventCategorizer`: the tags by SQL, `EventRepository::findCategoryCandidates()`, then the guess, same rule, `EventCategoryResolverTest`), writes only what changed and refreshes those documents (`--reindex`: every categorized event's). A member's free-text category of before becomes a theme on their next edit. Indexed as `categorySlug` (a keyword: added to an existing index with `PUT _mapping`, then `--reindex`), the `category` filter of the API and `search_events` (`SearchEvent::$category`, replacing their agenda type); read by the structured data (`EventSchemaType`). Its pages are `/{location}/agenda/sortir/{slug}` (`CategorySlugRequirement`, the agenda's "univers" filter: every category with events in the search, the busiest first, each unfolding to its busiest tags mapped to none), `noindex, follow` and out of the sitemap under 4 events, as tag pages are (`TagPageIndexingPolicy`); the header menu, the footer, the location's introduction and the 404 list the eight of `Category::getMenu()`. Famille and Étudiant are audiences too (`App\Enum\Audience`, the two agenda types kept, found nightly by full text by `app:events:classify-agenda-types` into `Event::$agendaTypes`): their pages list the events of the category and those of the audience (`Category::getAudience()`). A tag mapped to a category is the category: its page 301s to the category's (filters kept, page dropped), and it is left out of the sitemap, the "Thèmes du moment" and the tags under a category
