# API Components Bundle (Work in Progress)
[![SymfonyInsight](https://insight.symfony.com/projects/d5fac2e0-7a02-4f41-8427-b4ed49092bd9/big.svg)](https://insight.symfony.com/projects/d5fac2e0-7a02-4f41-8427-b4ed49092bd9)

[![CI](https://github.com/components-web-app/api-components-bundle/workflows/CI/badge.svg?branch=main)](https://github.com/components-web-app/api-components-bundle/actions?query=workflow%3ACI)
[![Maintainability](https://api.codeclimate.com/v1/badges/6d388db1c65f6a76a41c/maintainability)](https://codeclimate.com/github/components-web-app/api-components-bundle/maintainability)
[![codecov](https://codecov.io/gh/components-web-app/api-components-bundle/branch/main/graph/badge.svg)](https://codecov.io/gh/components-web-app/api-components-bundle)

###### PHPUnit Testing Only

[![Mutation testing badge](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fcomponents-web-app%2Fapi-components-bundle%2Fmain)](https://dashboard.stryker-mutator.io/reports/github.com/components-web-app/api-components-bundle/main)

#### Creates a flexible API for a website's structure, reusable components and common functionality.

### **[Read the documentation](https://cwa.rocks/api/bundle-setup)**

## Requirements

- PHP 8.5
- Symfony `^7.4 || ^8.1`
- API Platform `^4.4 || ^5.0`
- Doctrine ORM 3

## Quick start

The [CWA template](https://github.com/components-web-app/components-web-app) is a working site with this bundle, the Nuxt front end and the infrastructure already set up. With Docker running, Node 22.13+ and pnpm 12:

```bash
pnpm create cwa my-project
```

See [Installation](https://cwa.rocks/getting-started/installation) for the prompts and how to sign in.

To add the bundle to an existing Symfony application:

```bash
composer require "components-web-app/api-components-bundle:^2.0@alpha"
```

There is no Flex recipe, so follow [Bundle Setup](https://cwa.rocks/api/bundle-setup) for the entities and configuration it needs.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the tests and checks.

## Sponsors

[Blackfire](https://blackfire.io/)

## Contributors ✨

Thanks goes to these wonderful people ([emoji key](https://allcontributors.org/docs/en/emoji-key)):

<!-- ALL-CONTRIBUTORS-LIST:START - Do not remove or modify this section -->
<!-- prettier-ignore-start -->
<!-- markdownlint-disable -->
<table>
  <tr>
    <td align="center"><a href="https://les-tilleuls.coop"><img src="https://avatars1.githubusercontent.com/u/407859?v=4" width="60px;" alt=""/><br /><sub><b>Vincent</b></sub></a><br /><a href="https://github.com/components-web-app/api-components-bundle/commits?author=vincentchalamon" title="Code">💻</a> <a href="#ideas-vincentchalamon" title="Ideas, Planning, & Feedback">🤔</a> <a href="https://github.com/components-web-app/api-components-bundle/pulls?q=is%3Apr+reviewed-by%3Avincentchalamon" title="Reviewed Pull Requests">👀</a></td>
    <td align="center"><a href="https://github.com/PierreRebeilleau"><img src="https://avatars1.githubusercontent.com/u/49146882?v=4" width="60px;" alt=""/><br /><sub><b>Pierre Rebeilleau</b></sub></a><br /><a href="https://github.com/components-web-app/api-components-bundle/commits?author=PierreRebeilleau" title="Tests">⚠️</a></td>
    <td align="center"><a href="https://github.com/chalasr"><img src="https://avatars0.githubusercontent.com/u/7502063?v=4" width="60px;" alt=""/><br /><sub><b>Robin Chalas</b></sub></a><br /><a href="https://github.com/components-web-app/api-components-bundle/commits?author=chalasr" title="Code">💻</a></td>
    <td align="center"><a href="https://soyuka.me"><img src="https://avatars3.githubusercontent.com/u/1321971?v=4" width="60px;" alt=""/><br /><sub><b>Antoine Bluchet</b></sub></a><br /><a href="https://github.com/components-web-app/api-components-bundle/issues?q=author%3Asoyuka" title="Bug reports">🐛</a></td>
    <td align="center"><a href="https://twitter.com/maxhelias"><img src="https://avatars2.githubusercontent.com/u/12966574?v=4" width="60px;" alt=""/><br /><sub><b>Maxime Helias</b></sub></a><br /><a href="https://github.com/components-web-app/api-components-bundle/commits?author=maxhelias" title="Documentation">📖</a></td>
  </tr>
</table>

<!-- markdownlint-enable -->
<!-- prettier-ignore-end -->
<!-- ALL-CONTRIBUTORS-LIST:END -->

This project follows the [all-contributors](https://github.com/all-contributors/all-contributors) specification. Contributions of any kind are welcome!
