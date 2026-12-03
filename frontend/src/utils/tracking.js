// Eventi di Google Analytics per il negozio: vista prodotto, aggiunta al carrello, inizio checkout e
// acquisto. Partono solo con il consenso ai cookie (vedi trackEvent in cookieConsent.js) e non
// contengono dati personali: solo prodotti, quantità e importi.

import { itemName, itemPrice } from './cart'
import { trackEvent } from './cookieConsent'

const CURRENCY = 'EUR'

const money = (value) => Math.round((Number(value) || 0) * 100) / 100

function productItem(product, variant = null, quantity = 1) {
  return {
    item_id: String(product.id),
    item_name: product.name,
    item_variant: variant?.name,
    item_category: product.category?.name,
    item_brand: product.brand?.name,
    price: money(variant?.price ?? product.price),
    quantity,
  }
}

export function trackViewItem(product) {
  trackEvent('view_item', { currency: CURRENCY, value: money(product.price), items: [productItem(product)] })
}

export function trackAddToCart(product, variant, quantity) {
  const item = productItem(product, variant, quantity)
  trackEvent('add_to_cart', { currency: CURRENCY, value: money(item.price * quantity), items: [item] })
}

/** `items`: righe del carrello ({ product, variantId, quantity }). */
export function trackBeginCheckout(items) {
  const lines = items.map((line) => ({
    item_id: String(line.product.id),
    item_name: itemName(line),
    price: money(itemPrice(line)),
    quantity: line.quantity,
  }))

  trackEvent('begin_checkout', {
    currency: CURRENCY,
    value: money(lines.reduce((sum, line) => sum + line.price * line.quantity, 0)),
    items: lines,
  })
}

/** `order`: l'ordine appena creato, come lo restituisce POST /orders. */
export function trackPurchase(order) {
  trackEvent('purchase', {
    transaction_id: String(order.id),
    currency: CURRENCY,
    value: money(order.total),
    shipping: money(order.shipping_cost),
    coupon: order.discount?.code,
    items: (order.items ?? []).map((line) => ({
      item_id: String(line.product_id),
      item_name: line.product?.name,
      item_variant: line.variant?.name,
      price: money(line.unit_price),
      quantity: line.quantity,
    })),
  })
}
