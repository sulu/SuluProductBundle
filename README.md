# Sulu Product Bundle

## Database migrations

The bundle ships Doctrine migrations for data it changes itself, under the namespace
`Sulu\Product\Migrations`. They are registered when `doctrine/doctrine-migrations-bundle` is
enabled. After an update, run `bin/console doctrine:migrations:migrate` and clear the cache.

`Version20261209120000` renames the stored attribute types `text`, `text_area`, `options`,
`multi_options` and `range` to `text_single_line`, `text_multi_line`, `option_single`,
`option_multi` and `number_range`, in attributes and in trashed attributes. Until it has run, an
attribute with an old type has no form and no value. The search index does not store the type, so
no reindex is needed.

## Product route

The route field of a product lives in the `product_details` form and in the `product_variant`
overlay, not in the product template. Its field type and its params are configured once for the
whole project, so a form does not repeat them:

```yaml
sulu_product:
    route:
        type: route # default, e.g. "page_tree_route" for a route below a page
        params:
            route_schema: "/products/{implode('-', object)}" # default
```

`params` takes any key the configured field type understands and forwards it to the field as-is;
`route_schema` is the one the `route` field reads to generate the URL out of the fields tagged
`sulu.rlp.part`. A param configured here wins over the same param declared in the form XML. Both
forms get the same type and the same params.

`route_schema` defaults to the value above, so a product URL starts with `/products/` without any
configuration. A project overrides that key or adds params of its own, and the default stays for
every key the project does not set.

The same field is added invisibly to every product template, because `RoutableDataMapper` of the
content package reads the route property off the template metadata. A template declaring its own
`url` property keeps it and only receives the configured type and params.

## Main category

A product has an optional main category in the details form. Setting it adds the category to the
excerpt categories of the product, removing or changing it takes the previous one out again.
The excerpt categories always keep the main category, so a smart content query by category finds the
product. The main category is stored per locale, like the excerpt categories.

`root_key` limits the selection to the descendants of one category. The key is the one of the
category, not its id, so it is the same in every environment. The root category itself cannot be
chosen. Without `root_key` every category can be chosen.

```yaml
sulu_product:
    main_category:
        root_key: shop
```

The admin only lists the descendants, and saving a main category outside of them fails. A main
category that was stored before the root key changed stays valid as long as it is not changed.

## Variant URLs

Who owns the route of a product with variants is set once for the project:

```yaml
sulu_product:
    variants:
        routing: per_variant # default, or "per_product"
        query_parameter: variant # per_product only
```

With `per_variant` a variant owns its route: the URL field is mandatory on the variant overlay, so
every variant carries an address of its own. A product with variants owns none, it is reached
through its variants, which is why the field is hidden for that type and the route guard drops one
that reaches such a product programmatically.

With `per_product` the product with variants owns the route, edited on its details tab, and a
variant has none: the field is removed from the variant overlay and the route guard drops a
variant's route. A variant is reached as `<product URL>?variant=<code>`, which renders the product
with the variant as `product.currentVariant`. `query_parameter` renames the parameter. Without the
parameter, or with a code that names no published variant of the product, the page renders the
product with `currentVariant` null. The bundle generates no `?variant=` URL: building the link to a
variant is up to the project.

The MCP tools follow the mode: the create and update tools complete the URL of a product with
variants and warn when it has none, the variant create tool ignores `url` and says so, and the
completeness hints ask a variant for no URL. A product selection offers only the types that own a
route.

The mode is chosen when a project is set up. Switching it later leaves the existing routes as they
are, so the project migrates them itself.

## Variant publishing

A variant is published on its own, from the variants tab of its product: select variants in the
list and use "Publishing" in the toolbar, which needs the live permission. Publish skips variants
without content in the current locale and variants already published without changes, unpublish
only acts on published ones. The list marks unpublished variants and variants shown in a fallback
locale, the same way the article list does.

A variant renders its product's content, so it is only live together with its product: publishing
a variant is refused while its product is not published in that locale, and unpublishing the
product or removing its translation unpublishes its variants there. Publishing the product leaves
its variants as they are, and saving a variant does not mark its product as changed.

A variant takes part in the request workflow of its product template (`sulu_content.request_workflows`,
resource key `products`), with a request of its own per locale. An open request locks the variant, not
its product. A review can be requested before the product is published, the approved variant then
waits for it. Unpublishing the product cancels the review of a live variant, and the "Publishing"
action skips variants in review. The SEO, excerpt and publish-required rules do not apply to variants.

The action calls `POST /admin/api/products/{parentId}/variants/{id}?action=publish` (or
`unpublish`), which answers `409` when the transition is not available, for example unpublishing
a variant that was never published or publishing one whose product is not published. The list
shows the reason for each variant it could not change.

## Variant attributes

A family attribute with the "variant" toggle is held by the product that carries the article: a
variant, or a product without variants. A product with variants holds only the shared attributes,
a variant only the variant attributes. The details form, its schema and the required check follow
the product type.

## Product in the website

A variant has no content of its own, so its page renders its product. With `per_variant` the
variant's URL does so: the route passes the product as the page's `object` and the variant as the
`variant` route default, and `localizations` link the variant's own URLs in the other locales. With
`per_product` the product's URL does so and `?variant=<code>` sets the `variant` route default;
`localizations` link the product's URLs. `resource`, `content` and `extension` are the product's.
`sulu_product.product_localizations_resolver` builds the localizations for the `products` resource
key; a project changes them by decorating that service. The `product` namespace carries:

- `product`: the parent, with `product.title`, the master data (`code`, `status`, ...),
  `product.attributes` (its own values), `product.associations` and `product.variants`. With
  `per_variant` a product with variants owns no route, so it has no `product.url`.
- `product.currentVariant`: the variant the URL asked for: `title`, `url`, `code`, ...,
  `attributes` (the variant's own values), `associations`.
- `product.variants`: every published variant of the parent with `title`, `url`, `code`, `status`
  and `position`. A project adds properties, which are merged into these defaults:

```yaml
sulu_product:
    variants:
        properties:
            image: product.image
```

A product without variants resolves as itself, with `product.url` and without `variants` or
`currentVariant`. A variant resolved as a reference (a product selection) or as a teaser resolves
as itself, without its product's content. A reference reaches the variant's product through
`product.parent.`, which offers what `product.` offers and is `null` for a product without parent.
Map it to a key of its own, since keys are shared across prefixes:

```xml
<property name="product" type="single_product_selection">
    <params>
        <param name="properties" type="collection">
            <param name="parentTitle" value="product.parent.title"/>
            <param name="parentShortDescription" value="product.parent.shortDescription"/>
        </param>
    </params>
</property>
```

`product.attributes` maps each attribute key to its `attribute`, its `value` and its
`formattedValue`. The `value` has the shape the admin API uses: a number, a text, an option key, a
date as `Y-m-d`, a list of option keys for a multi select, and for an attribute whose form has
several fields an object keyed by their names. A boolean is a real `true` or `false` here (the
admin API has the strings `"true"` and `"false"`). The `formattedValue` is the text to show, as the
attribute's type renders it: the option's name, the number in its display format with its unit, the
date in the locale. It is a bool for a boolean and `null` for an empty value.

```twig
{{ product.attributes.weight.formattedValue }}
{{ product.attributes.weight.value }}
{{ product.attributes.weight.attribute.key }}
```

To show a variant's attributes together with its product's, merge them in the template; the
variant's value wins on the same attribute:

```twig
{% set attributes = sulu_product_merge_attributes(product.attributes, product.currentVariant.attributes|default({})) %}
{% set groups = attributes|sulu_product_attribute_groups %}
```

## Number range attributes

An attribute of type "number_range" holds `from` and `to`, for example an operating temperature of -20 to
60 °C. Either bound may be empty, and the unit, `min`, `max` and `step` apply to both. In the
website, `product.attributes.<key>.value` is `{from: …, to: …}`, an empty bound `null`, rendered as
"from – to", or "≥ from" / "≤ to" when open on one side. A display format may place the bounds with
`%from%` and `%to%` (a missing bound is empty, so a format naming one is the editor's
responsibility); `%value%` and `%unit%` work as for numbers.

## Attribute types

An attribute type is its key and a form fragment `config/forms/AttributeType/product_attribute_<key>.xml`
whose fields are the values of the attribute. One field named `value` gives a plain value
(`{"<uuid>": 12.5}`), several fields give an object keyed by their names (a number range has `from` and `to`).
Every field is stored in a row of its own. A `select` field (a multi select) must be the only field
of its fragment and is stored in one row per selected option.

A field's type decides how it is stored: `number`, `date` (a timestamp, the admin API has `Y-m-d`),
`text_line`, `text_area` (both a text, the area keeps line breaks), `single_select` (a boolean
attribute stores 1 or 0) and `select`. A field type of your
own is read and written by a converter extending `AttributeValueConverter` (override
`normalizeField` and `denormalizeField`), registered as the service
`sulu_product.attribute_value_converter`; code depends on `AttributeValueConverterInterface`.
Register a type class implementing `AttributeTypeInterface` (key, and the options each field of the
fragment needs) as a service; it is tagged automatically. The type select lists the types by the
`sulu_product.attribute_type` tag's `priority`, highest first: the built-in ones run from 80 (`text_single_line`)
to 10 (date), so a type without a priority comes last. The search index and the filters only know
the built-in types.

The website shows the value of such a type as plain text, several fields joined by commas. A type
class that also implements `FormattableAttributeTypeInterface` renders the text itself in
`formatValue`. With `hasDisplayFormat` returning `true`, the attribute form offers the display
format field for the type; inject `AttributeDisplayFormatter` to place the value and placeholders
of your own in it:

```php
public function formatValue(AttributeInterface $attribute, mixed $value, string $locale): ?string
{
    if (!\is_array($value) || !isset($value['width'], $value['height'])) {
        return null;
    }

    return $this->displayFormatter->format($attribute, $value['width'] . ' × ' . $value['height'], [
        '%width%' => (string) $value['width'],
        '%height%' => (string) $value['height'],
    ]);
}
```

## Product family selection

`product_family_selection` (a list) and `single_product_family_selection` store family uuids. In
the website each family resolves to the shape of a product's `productFamily`:
`{uuid, key, externalIdentifier, name, image}`, with `name` in the requested locale or `null` and
`image` resolved as media or `null`. A family that no longer exists is left out of the list.

```xml
<property name="productFamilies" type="product_family_selection">
    <meta>
        <title lang="en">Product families</title>
    </meta>
</property>
```

## Product documents in the `website` index

A product is indexed into Sulu's shared `website` index, next to pages and articles. Only leaves
become documents: a product without variants, and the variants of a product that has them. A product
with variants is represented by its variants and gets no document of its own. A variant document
carries its own title and its parent's webspaces, and the `url` of its own route, which is empty
with `per_product`. The product code is searchable through the document's `content`.

`metadata.code` holds the code and `metadata.parentUrl` the url of the parent's route, when there
is one. With `per_product` a search result template links a variant through them:

```twig
{% set url = hit.url ?: hit.metadata.parentUrl|default(null) %}
{% if not hit.url and hit.metadata.code is defined %}
    {% set url = url ~ '?' ~ {variant: hit.metadata.code}|url_encode %}
{% endif %}
<a href="{{ sulu_content_path(url) }}">{{ hit.title }}</a>
```

The admin index keeps the opposite rule: it holds the parent, because the edit view belongs to it,
and skips variants.

### Product filters

A project with a catalogue page turns on the product family and the attribute values as filter
fields of an object field `product`, which `ProductSchemaLoader` adds to the index Sulu ships:

```yaml
sulu_product:
    search:
        website:
            additional_product_filters: true # default: false
```

Switching the option on or off adds or removes the whole `product` field, so the index needs
`bin/console cmsig:seal:reindex --index website --drop` afterwards.

| field | use |
|---|---|
| `productFamilyKey` | the key of the product family, empty only for a product without a family; filterable and facet |
| `attributes_text_values` | one `<attributeKey>:<optionKey>` entry per value of a filterable option attribute, `<attributeKey>:true` or `<attributeKey>:false` for a filterable boolean attribute, filterable and facet |
| `attributes_numeric_values.<attributeKey>` | the values of a filterable number or date attribute, or both bounds of a filterable number range, filterable and facet |

Only attributes with Filterable on get a filter field. An attribute key is reduced to letters, digits
and `_`, and prefixed with `a_` unless it starts with a letter. A variant carries its own values plus
those of its parent that the family does not mark variant-specific. The values of every attribute,
filterable or not, are added to the searchable `content` as `<label>: <value>`; a boolean adds only
its label and only when true, so a search for it does not find the products answered with no.

A number range stores its bounds as two values of one field, so two conditions on the same field
select by range: `field <= x` and `field >= x` find the ranges containing `x`, `field <= b` and
`field >= a` those overlapping `a` to `b`. An open side is stored as the attribute's Min or Max,
without one as `-2147483648` or `2147483647` (the 32-bit integer limits), so a value beyond these
limits is not found in an open range.

**Facets on a number range include these stored limits.** Once a product has an open side and the
attribute has no Min or Max for it, `Facet::minMax()` returns `-2147483648` or `2147483647` as the
minimum or maximum, and `Facet::count()` lists it as a value. Set Min and Max on an attribute whose
facet feeds a slider or a value list, or leave the two limits out when rendering the facet.

The product family name, external identifier, short description and details image are indexed
without this option: the first three as `content`, the image where neither the template nor the
excerpt has one.

Options and boolean attributes need no field of their own, so adding one changes no schema. A
number, number range or date attribute does, when it is created filterable or its Filterable flag
or key changes: the loader reads the attribute table, and the live index only learns the change
when it is recreated, which is never automatic:

    bin/console cmsig:seal:reindex --index website --drop

Run it before a product with a value for the new attribute is published. An engine with a strict
mapping, such as Elasticsearch, rejects a document that carries a field its index does not know, so
until the recreation such a product does not index at all. The schema is read once per container, so
a long-running process such as a Messenger worker sees a new attribute only after a restart.

### Searching products

The bundle ships no route, controller or template for a catalogue page. A project builds its own
overview controller on SEAL's `EngineInterface`, which is autowirable, and restricts the search to
the product documents of the current locale and webspace:

```php
use CmsIg\Seal\Search\Condition\Condition;
use CmsIg\Seal\Search\Facet\Facet;
use Sulu\Product\Domain\Model\ProductInterface;

$result = $engine->createSearchBuilder('website')
    ->addFilter(Condition::equal('resourceKey', ProductInterface::RESOURCE_KEY))
    ->addFilter(Condition::equal('locale', $locale))
    ->addFilter(Condition::equal('webspaces', $webspaceKey))
    ->addFilter(Condition::search($term))
    ->addFilter(Condition::equal('product.attributes_text_values', 'colour:black'))
    ->addFilter(Condition::greaterThanEqual('product.attributes_numeric_values.weight', 20.0))
    ->addFacet(Facet::count('product.attributes_numeric_values.weight'))
    ->limit(24)
    ->offset(0)
    ->getResult();
```

Nested fields need an adapter that resolves a dotted path, such as Elasticsearch or Loupe; the
memory adapter does not.

Sulu's own site search needs none of this: it finds products next to pages and articles.

## Association form overrides

The bundle generates a `product_associations` form with one field per configured
`sulu_product.association_types` key. A project overrides that form by shipping its own form
XML using the same `product_associations` key in a directory registered under
`sulu_admin.forms.directories`. The Sulu skeleton registers `config/forms` by default.

Rules for the declared fields:

- The field name must be `associations/<type>`, where `<type>` is a configured
  `sulu_product.association_types` key.
- Only the type `product_selection` is allowed. No other field type maps to product
  associations.
- A `properties` collection param declares which target properties resolve, in addition to the
  always-resolved `title`, `url`, `code`, `externalIdentifier`, `status`, `productFamily`,
  `position`, `image` and `shortDescription`. The last two are template fields, so a project whose
  `product_details.xml` drops them resolves without them instead of failing.
- Declared fields are never regenerated or relabeled, so add `<meta><title>` yourself.
- Invalid fields fail `cache:warmup`.

```xml
<!-- <project>/config/forms/product_associations.xml -->
<form xmlns="http://schemas.sulu.io/template/template">
    <key>product_associations</key>

    <properties>
        <property name="associations/alternative" type="product_selection">
            <params>
                <param name="properties" type="collection">
                    <param name="image" value="image"/>
                    <param name="code" value="code"/>
                </param>
            </params>
        </property>
    </properties>
</form>
```

Types the project does not declare keep their generated field, label and layout.

## AI agent tools

With `symfony/ai-agent` installed, the bundle registers six read-only tools, tagged `ai.tool`, so
a Symfony AI agent can look up products for a chatbot. Without that package the tools stay untagged:

```bash
composer require symfony/ai-agent
```

Each tool is a plain `#[AsTool]` class in `UserInterface\Agent\Tool`. It loads and runs without
`symfony/ai-agent`, so the classes are always registered (`sulu_product.ai_<name>`) and only the
`ai.tool` tag depends on the package. A project that wants the same lookups through a different
integration (e.g. MCP) can depend on these services directly.

| Tool | Purpose |
| --- | --- |
| `sulu_product_get_products` | Search published products by keyword, article code, or product family. |
| `sulu_product_get_attributes` | List the known specification attributes: key, name, type, group, unit, options. |
| `sulu_product_get_attribute_values` | List the actual values seen for one attribute, most common first. |
| `sulu_product_search_products_by_attributes` | Search products by one or more attribute values (spec, color, ...). |
| `sulu_product_get_product_details` | Get the full specification sheet of one product by its exact code. |
| `sulu_product_get_related_products` | Get a product's variants and configured associations. |

Every tool only reads live, current-version content; drafts are never exposed to the agent. The
`@param` lines of a tool's docblock are the parameter descriptions an agent sees, but only the
first line of each one reaches it, so every description fits on one line. Guidance that does not
fit belongs in the tool's `description`.

Collect the tagged services into a `Toolbox` and pass it to an `Agent` as usual:

```php
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

$toolbox = new Toolbox($tools); // every service tagged `ai.tool`
$agent = new Agent($platform, $model, toolbox: $toolbox);

$agent->call(new MessageBag(Message::ofUser('Which products come in a heavy-duty finish?')));
```

## MCP tools

With [`sulu/mcp-bundle`](https://github.com/sulu/SuluMcpBundle) installed, the bundle adds product
tools to its MCP server, so an MCP client such as Claude.ai or Claude Code can work with products:

```bash
composer require sulu/mcp-bundle
```

The bundle has no other link to the MCP bundle. It registers its own tools and a content type
extension for the resource key `products`. The MCP bundle's generic tools (`sulu_content_search`,
`sulu_content_publish`, `sulu_block_*` and so on) then accept `products` as `resourceKey`.

| Tool | Purpose |
| --- | --- |
| `sulu_product_list` | List products with optional filters. Variants only on request. |
| `sulu_product_get` | Get one product with its attribute values. Also resolves a variant. |
| `sulu_product_variant_list` | List the variants of a product. |
| `sulu_product_family_list` | List the product families. |
| `sulu_product_association_type_list` | List the association types, such as accessory or alternative, that `associations` of the create and update tools take. |
| `sulu_attribute_list` | List the attributes with their keys, types and options. |
| `sulu_attribute_value_list` | List the values products carry for one attribute, with the value to search by. |
| `sulu_product_get_products` | Search published products by keyword, article code or family. |
| `sulu_product_search_products_by_attributes` | Search products by attribute values. |
| `sulu_product_create` | Create a product draft. With the route type `route` and without `content.url`, the URL is generated from the title. Needs `product_write`. |
| `sulu_product_update` | Update a product draft. Needs `product_write`. |
| `sulu_product_variant_create` | Create a variant draft. With the route type `route` and without `url`, the URL is generated from the title. Needs `product_write`. |
| `sulu_product_variant_update` | Update a variant draft. Needs `product_write`. |

Every product or variant that these tools return carries `resourceKey` (`products`) next to its `uuid`. For a product, `sulu_admin_link_generate` takes `resourceKey`, `resourceId` (the product `uuid`) and `locale`. A variant has no admin link yet. The two search tools return the article `code` per row and no `uuid`.

The tools check the caller's permissions on these security contexts:

- `sulu.product.products`: view for the product and variant read tools, the two search tools and `sulu_attribute_value_list`, because it returns values and counts of products. Edit for the update tools, edit and add for the create tools.
- `sulu.product.product_families`: view for `sulu_product_family_list`.
- `sulu.product.attributes`: view for `sulu_attribute_list` and `sulu_attribute_value_list`.

The four write tools change data, so they are off by default. Enable them in the MCP bundle's configuration:

```yaml
# config/packages/sulu_mcp.yaml
sulu_mcp:
    dangerous_tools:
        product_write: true
```

Publishing, unpublishing and deleting a product go through the generic tools with
`resourceKey: products` and are gated by the MCP bundle's `publish` and `delete` flags.

`product_write` covers only the four product tools. `sulu_block_add`, `sulu_block_update` and `sulu_block_reorder` accept `resourceKey: products` and write product drafts without it. They need edit on `sulu.product.products`, the same as for pages and articles.

A ready-made prompt for the MCP client is in [docs/PRODUCT_ASSISTANT_PROMPT.md](docs/PRODUCT_ASSISTANT_PROMPT.md).
