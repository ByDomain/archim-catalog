# archim/catalog

The catalog of [ArchIM](https://github.com/ByDomain/ArchIM)'s product information management: the office of sales. It
turns product definitions into offers (what is offered, under which commercial name and description, in which channel,
market and language, from when to when) and answers search and filtering questions over them. It learns about
products and parties only from the public events of Product, Product attribution and Party.

## What it answers

- What do we offer in a channel, market and language today?
- Which offers match these criteria: category, feature values of the definition, validity, metadata?
- Is this offer complete for its channel?
- Which offers are affected by a new version of a product definition?

## What it provides

- Catalog entries that refer to a product definition, not to a version: an offer shows the version valid at the moment
  asked about, so a new version reaches it without touching the entry. Texts per locale, channels, validity and open
  metadata; draft, published, withdrawn.
- Category trees per channel, revised as a whole, and entries placed in them.
- Full-text search over entries and definitions, narrowed by category, by the features of the valid version and by
  metadata.
- Completeness of an entry for a channel against the requirements you configure.
- Related offers (replacements, accessories, spare parts) from Product's public events, and the parties behind a
  product from Product attribution's and Party's, where those modules run; entries of a withdrawn definition are
  withdrawn through events only.
- Public events of published, changed and withdrawn entries and of category trees.

## Documentation

- [Catalog in the target model][catalog]: model, published language, dependencies and decisions.
- [Using a module][using-a-module]: wiring, database, processes and integration.
- [`archim/catalog-contract`][catalog-contract]: the JSON Schemas of Catalog's messages.

## License

Apache License 2.0: see the `LICENSE` file.

[using-a-module]: https://github.com/ByDomain/ArchIM/blob/master/docs/knowledge-base/engineering/using-a-module.md
[catalog]: https://github.com/ByDomain/ArchIM/blob/master/docs/knowledge-base/target-model/contexts/catalog.md
[catalog-contract]: https://github.com/ByDomain/ArchIM/tree/master/packages/catalog-contract
