# Client Admin Portal

A standalone WordPress plugin that exposes a simplified WooCommerce management dashboard for client managers. It provides restricted access to orders, customers, products, and ad campaigns, complete with analytics and a frontend shortcode for rendering ads.

## Features

- **Client Dashboard** – Adds a dedicated `Client Dashboard` menu for the `client_manager` role with pages for Orders, Customers, Products, and Ad Management.
- **Orders** – Recent order list with totals, status, and quick access to the WooCommerce order screen. Includes CSV export.
- **Customers** – Customer overview table with total orders and total spent.
- **Products** – Create, edit, and soft-delete products (trash) with category assignment, pricing, and short descriptions.
- **Ad Management** – Custom post type for campaigns with image uploads (up to 5 images ≤ 500KB), scheduling, enable/disable toggle, and analytics (views & clicks).
- **Shortcode** – `[client_ads id="campaign_slug_or_id"]` renders a campaign when active. Uses Swiper.js slider for multi-image campaigns.
- **Permissions** – Adds a `client_manager` role with a focused capability set and hides other admin menus for that role.

## Usage

1. Activate WooCommerce and this plugin.
2. Create or assign a user with the `client_manager` role.
3. Clients log in to `/wp-admin` and will only see the Client Dashboard menus.
4. Manage orders, customers, products, and ad campaigns directly from the dashboard pages.
5. Embed ad campaigns on the frontend using the shortcode.

## Development Notes

- Swiper assets are loaded from the CDN (`cdn.jsdelivr.net`) only when a multi-image campaign is rendered.
- Analytics counters are stored as post meta and updated on views (shortcode render) and clicks (redirect endpoint).
- Campaign images are stored as attachment IDs; removing an image from the meta box detaches it from the campaign.

