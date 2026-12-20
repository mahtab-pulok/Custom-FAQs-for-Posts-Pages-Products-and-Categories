# Custom FAQs for Posts, Pages, Products and Categories

A WooCommerce plugin that adds FAQs to products, product categories, posts and pages, with automatic FAQPage schema.

Version 1.8.9 | Author: Mahtab Pulok | License: GPL-2.0-or-later

## Features

- FAQs for each product and each product category.
- Global FAQs: write once, show on many products or categories (with Implement and Exclude rules).
- Product page placement: Inside Tab Group, After Tab Group or Custom Section (any hook).
- Category page placement: After Category Description, After Product List or Custom Section.
- Block editor block and Elementor widget for posts, pages and templates.
- Shortcode for page builders: `[custom_product_and_category_faq]`
- Dropdown or Plain design, background colours, Additional CSS, optional image per FAQ.
- FAQPage schema (JSON-LD) with an On/Off switch for the whole plugin and for each page.

## Requirements

WordPress 5.8+, PHP 7.4+, WooCommerce. Elementor 3.5+ is needed only for the widget.

## Installation

1. Plugins > Add New > Upload Plugin, choose the zip, then Activate. The folder inside the zip must be `custom-product-faq`.
2. Open Settings > Custom FAQ.

## Usage

- Product: edit the product, open the "Custom FAQ" tab in Product data.
- Category: edit the product category and use the FAQs section.
- Other pages: use the "Custom FAQ" block or the Elementor widget.
- Custom Elementor, ShopLentor or ShopEngine templates: use the shortcode or the Elementor widget.

A FAQ needs both a question and an answer. Up to 100 FAQs per item.

## Developer filters

`cpf_faq_auto_display`, `cpf_faq_builder_plugins`, `cpf_faq_heading`, `cpf_faq_tab_title`, `cpf_faq_product_section_hook`, `cpf_faq_enable_schema`, `cpf_faq_image_size`, `cpf_faq_category_location`, `cpf_faq_brand_taxonomy`

## Data

FAQs stay in your own database and are kept if you delete the plugin. No external services are used.
