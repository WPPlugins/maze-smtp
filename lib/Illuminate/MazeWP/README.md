# MazeWP Illuminate

MazeWP Illuminate is a PHP framework for building WordPress plugins with a Laravel-inspired application structure. It runs inside WordPress, uses its plugin lifecycle and database connection, and does not promise Laravel API compatibility.

## WordPress framework landscape

This is a broad, selected landscape of projects with public documentation or source code, not a ranking. The scope column distinguishes plugin frameworks from full-site stacks, theme tools, libraries, and scaffolds. Availability and maintenance can change. Along with Laravel stock framework, these repositories and codes has been researched. All sources are released under MIT or GPL license at the time of the research.

| Project | Scope | Publicly documented focus |
| --- | --- | --- |
| **MazeWP Illuminate** | Plugin framework | Namespaced per-plugin copy with a selectable component and feature profile. |
| [AvelPress](https://avelpress.com/) | Plugin and theme framework | Laravel-style routing, models, ORM, CLI generators, and production ZIP builds. |
| [WpMVC](https://wpmvc.com/docs/architecture) | Plugin framework | MVC, service container, providers, and dependency isolation. |
| [Nikogin](https://github.com/nikogin-wp/nikogin) | Emerging plugin framework | Attribute-based hook discovery, a service container, controllers, and CLI generators. The linked repository is its plugin skeleton. |
| [WP Bones](https://wpbones.com/) | Plugin framework | Providers, Blade, Eloquent, migrations, and plugin CLI. |
| [WPZylos](https://wpzylos.com/packages/) | Modular plugin framework | Independently usable packages for routing, data, security, and tooling. |
| [WP MVC](https://wpmvc.org/) | MVC framework | Models, views, and controllers running within WordPress. This is separate from WpMVC. |
| [The Code Company's WPMVC](https://github.com/TheCodeCompany/wpmvc) | MVC framework | Thin MVC library for WordPress applications; its repository labels it alpha. |
| [WordPress Plus](https://github.com/alireza10up/wordpress-plus) | Plugin microframework | MVC, routing, custom post types, ORM, and Composer support. |
| [WPFrame](https://github.com/initflex/wpframe) | Plugin framework | MVC and front-controller patterns, with Blade, Eloquent, and a CLI. |
| [Themeum Framework](https://github.com/themeum/framework) | Plugin framework | Composer integration and a namespace-scoped build workflow for distributed plugins. |
| [WP Framework by 10up](https://github.com/10up/wp-framework) | Shared plugin and theme library | Reusable functionality shared across WordPress themes and plugins. |
| [Tangible Framework](https://github.com/TangibleInc/framework) | Shared modular framework | Feature modules designed to be used across WordPress plugins. |
| [Underpin](https://github.com/Underpin-WP/underpin) | Plugin and theme framework | Composer-based utilities, registries, and patterns for extending WordPress. |
| [Saltus Framework](https://github.com/SaltusDev/saltus-framework) | Focused plugin framework | Custom post types, taxonomies, meta boxes, settings pages, and admin tooling. |
| [Piklist](https://piklist.github.io/docs/about-piklist/) | Plugin and theme toolkit | Code-based fields, forms, settings, and other WordPress development helpers. |
| [Launchpad](https://github.com/wp-launchpad/launchpad) | Plugin framework | A framework for building modern PHP WordPress plugins. |
| [WP Plugin Framework (Adzadz)](https://github.com/adzadzadz/wp-plugin-framework) | MVC plugin framework | MVC structure and Composer-based plugin development. |
| [WPPF (Codeflower)](https://github.com/kyle-niemiec/wp-plugin-framework) | Modular plugin framework and CLI | Modules, WordPress API helpers, and scaffolding commands. |
| [WP Lumen Plugin Framework](https://github.com/bayareawebpro/wp-lumen-plugin-framework) | Archived plugin starter | Lumen-powered plugin structure with models, controllers, routes, and lifecycle examples; development has ended. |
| [Roots Acorn](https://roots.io/acorn/docs/installation/) | Laravel integration | Boots a Laravel application container in WordPress and exposes Laravel features. |
| [Pollora](https://pollora.dev/) | Full-site Laravel stack | Runs WordPress inside a Laravel application and adds modular WordPress packages. |
| [Themosis](https://framework.themosis.com/) | WordPress application stack | MVC, routes, templates, and WordPress-specific application tools. |
| [TypeRocket](https://typerocket.com/docs/v5/) | MVC and UI framework | Routing, models, admin UI, and plugin, theme, or Composer installation. |
| [WP Emerge](https://docs.wpemerge.com/) | MVC microframework | Routes, controllers, middleware, views, and a service container. |
| [WPFluent](https://plugins.svn.wordpress.org/fluentform/trunk/vendor/wpfluent/) | Product framework | Laravel-like framework used by FluentCRM and related Fluent products. |
| [WordForge](https://packagist.org/packages/codemystify/wordforge) | Focused plugin library | Laravel-inspired REST routing and request validation. |
| [WPLib](https://github-wiki-see.page/m/wplib/wplib/wiki) | Application library | Modules and model/view conventions for custom WordPress applications; linked material is historical. |
| [Lumberjack](https://docs.lumberjack.rareloop.com/) | Theme framework | MVC patterns built around Timber and Twig. |
| [Sage](https://roots.io/sage/docs/installation/) | Starter theme | Modern WordPress theme development and asset building. |
| [Bedrock](https://roots.io/bedrock/docs/installation/) | Site boilerplate | Composer-managed WordPress installation and environment configuration. |
| [Radicle](https://roots.io/radicle/) | Whole-site stack | Combines Roots projects including Acorn, Bedrock, Sage, and Trellis. |
| [WordPress Plugin Boilerplate](https://github.com/DevinVinson/WordPress-Plugin-Boilerplate) | Plugin scaffold | An organized, object-oriented starting structure rather than a runtime framework. |

## License

MazeWP Illuminate is licensed under the [MIT License](https://github.com/iIluminate/mazewp-mvc/blob/main/LICENSE).
