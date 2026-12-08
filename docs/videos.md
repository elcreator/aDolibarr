# Videos

Back to the [README](../README.md).

Recorded on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand: an Evolution CMS 3.5 shop with sCommerce, aFina with aFinaStripe, aDolibarr exporting to Dolibarr 20, aVoucher and eMCP. Payments run on a local Stripe Checkout mock: no real money. Click a clip for the MP4. The full gallery is in [elcreator/videoassets](https://github.com/elcreator/videoassets/tree/main/evo-shop-demo).

## In Dolibarr

### One sales order per paid order

Lines by SKU with their VAT, delivery included, validated, with the shop order number as the customer reference.

[![Dolibarr sales order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/37-dolibarr-sales-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/37-dolibarr-sales-order.mp4)

### A gift card is an advance

A candle and a 50 EUR gift card: the card is sold at 0 % VAT; VAT is due when it is spent on goods.

[![Gift card liability](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/38-dolibarr-gift-card-liability.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/38-dolibarr-gift-card-liability.mp4)

### Promo before VAT, gift card as payment

HOME10 lowers the price before VAT; the gift card is the payment method, not a discount.

[![Promo and gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/39-dolibarr-promo-and-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/39-dolibarr-promo-and-gift-card.mp4)

### An order paid only with a gift card

A mug paid in full with a gift card: in Dolibarr the line keeps its 20 % VAT and the payment method is *Gift card*.

[![Gift card only order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/54-dolibarr-gift-card-only-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/54-dolibarr-gift-card-only-order.mp4)

### The Dolibarr order is cancelled too

The same order, cancelled and fully refunded in the shop: aDolibarr cancels the sales order it exported. It touches only its own validated order that is not shipped or invoiced.

[![Dolibarr order cancelled](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/56-dolibarr-order-cancelled.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/56-dolibarr-order-cancelled.mp4)

## Repairing an export in the manager

### A failed delivery with a remedy

Filtered by `UNMAPPED_PRODUCT`: two orders cannot reach Dolibarr because HOME-VASE has no Dolibarr product mapped.

[![Failed deliveries](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/17-afina-failed-deliveries.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/17-afina-failed-deliveries.mp4)

### Retry with a reason

A dead delivery is queued again, recorded with the reason.

[![Retry a delivery](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/18-afina-retry-delivery.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/18-afina-retry-delivery.mp4)

### A mapping fixes the export

The missing product is listed under *Missing mappings*. The ref `VASE-STONE` is refused, with its id 8 suggested; saving Dolibarr product 8 lets the waiting orders through.

[![Mapping fix](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/20-afina-mapping-fix.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/20-afina-mapping-fix.mp4)

### A site without sCommerce

The same stack on port 8623 without sCommerce: a payment arrived, aDolibarr has no order source, and the remedy says to install sCommerce and redeliver.

[![Without sCommerce](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/25-no-scommerce.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/25-no-scommerce.mp4)

## Dolibarr down, then back

### Dolibarr down: the export pauses

Dolibarr was stopped and a customer paid (off camera). The export consumer pauses instead of spending attempts, and probes every minute.

[![Outage paused](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/42-dolibarr-outage-paused.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/42-dolibarr-outage-paused.mp4)

### The agent sees the pause

`adolibarr.order` for the order paid during the same outage: state paused, Dolibarr down, next probe due.

[![Order paused](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/43-mcp-order-paused.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/43-mcp-order-paused.mp4)

### Dolibarr back: exported once

Dolibarr was started again (off camera); the next probe lifted the pause and the order arrived as exactly one sales order.

[![Back and exported once](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/44-dolibarr-back-exported-once.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/44-dolibarr-back-exported-once.mp4)

## AI agents through eMCP

### Is the order in Dolibarr?

`adolibarr.order`: exported as SO2612-0003, validated and verified against Dolibarr.

[![Order in the ERP](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/28-mcp-order-in-erp.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/28-mcp-order-in-erp.mp4)

### The agent finds the unmapped product

A new vase order is not in Dolibarr; `adolibarr.unmapped` names HOME-VASE and the remedy.

[![Agent diagnoses](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/40-mcp-diagnose-unmapped.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/40-mcp-diagnose-unmapped.mp4)

### The admin agent saves the mapping

`adolibarr.mapping.save` with the ref `VASE-STONE` is refused with `suggested_value: 8`; saved again with product 8 and a reason, and the order retries by itself.

[![Agent saves mapping](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/41-mcp-agent-saves-mapping.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/41-mcp-agent-saves-mapping.mp4)

### Pausing the history lane

The admin agent pauses Dolibarr's history lane with a reason; live orders still flow.

[![History pause](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/33-mcp-history-pause.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/33-mcp-history-pause.mp4)
