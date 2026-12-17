# Woo Marketplace for AI Assistants

Lets a merchant connect their own AI assistant to their store and ask what they have bought on WooCommerce.com and what needs an update. If an administrator allows it, the assistant can also install those purchases and activate plugins.

**Status:** in development. Updating products is planned.

## Requirements

WordPress 7.0, WooCommerce 11.3, [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) 0.7.3 and PHP 7.4, or later. The merchant's computer needs Node.js 18 or later.

Works with Claude Desktop, Claude Code, Cursor and Codex. ChatGPT on the web needs OAuth, which the MCP Adapter does not offer yet.

## Try it

You need Docker and Node.js 22.13 or later.

```sh
npm install
npm run env:start
```

1. Open <http://localhost:8348/wp-admin> and sign in as `admin` with the password `password`.
2. Connect the store under **WooCommerce > Extensions > My subscriptions**.
3. Go to **WooCommerce > Settings > Advanced > WooCommerce.com**, find **WooCommerce.com MCP**, and create a connection.

Stop the site with `npm run env:stop`. `wp-env destroy` deletes its database, including the WooCommerce.com connection.

Never run `wp plugin uninstall` or delete the plugin from wp-admin on this site: the plugin folder is this source folder.

### Choose the WooCommerce.com server

The local site uses the real WooCommerce.com. To use a local copy of WooCommerce.com instead, change two settings under `config` in `.wp-env.json`:

| Setting | Value |
|---|---|
| `WOO_MARKETPLACE_DEV_WCCOM_URL` | Server to use, such as `https://woocommerce.test`. `""` (the default) is the real WooCommerce.com |
| `WOO_MARKETPLACE_DEV_WCCOM_HOST` | Where the container finds that server. `host.docker.internal` is your computer. Set to `""` for normal DNS |

To change them only for yourself, put them in `.wp-env.override.json`, which git ignores:

```json
{
	"config": {
		"WOO_MARKETPLACE_DEV_WCCOM_URL": "https://woocommerce.test"
	}
}
```

Then run `npm run env:start`. Disconnect the store before you switch servers, because a connection works only with the server that created it.

The code is in `dev/mu-plugins/local-wccom.php`. It runs only when the site's environment type is `local`, and must not be in a release build. Some parts of the marketplace screen load in the browser straight from the real WooCommerce.com, whatever the setting.

## Tools

| Tool | What it does | Available |
|---|---|---|
| `get-connection-status` | Shows whether the store is connected and what the assistant may do | Always |
| `list-purchases` | Lists purchases, subscriptions and updates | Always |
| `get-operation` | Shows the result of earlier installs and activations | Always |
| `install-product` | Installs one purchase and leaves it inactive | When installs are allowed |
| `activate-product` | Activates one installed plugin | When installs are allowed |

Installs are off until an administrator selects **Allow installs** in the same place as the connections. The setting applies to every assistant.

- Activating a plugin, or installing a theme, uses one of the subscription's sites.
- After activating a plugin, the store requests a few of its own pages. If one that worked before now fails, the plugin is switched off again. This finds crashes, not other problems.
- Themes can be installed but not activated. Multisite is not supported.

## Test

Tests use a separate site on port 8349 and fake every WooCommerce.com response.

```sh
composer install
npm run test:start
npm test
npm run lint
```

Call the server directly with an application password:

```sh
MCP_USER=... MCP_PASSWORD=... tests/e2e/mcp.sh tools/list
```

## Build

```sh
npm run build:zip
```

This creates `woo-marketplace-mcp.zip` from the last commit. It contains only the files listed in `bin/build-zip.sh`.

## Code

- `src/Gateway/WccomGateway.php` is the only code that calls WooCommerce's helper classes.
- `src/Mcp/ServerProvider.php` is the only code that calls the MCP Adapter.
- `src/Abilities/` has one class per tool.
- `src/Services/` installs and activates products, checks requirements, and keeps the lock and log.
- `src/Connect/` has the admin screen, connections and client formats.

The assistant's user has only `read` and `woo_marketplace_read`, plus `woo_marketplace_install` while installs are allowed. Do not give it core capabilities: an application password works on the whole REST API.
