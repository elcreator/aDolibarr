# Legal basis

Back to the [README](../README.md).

Rules of aDolibarr that follow from a law. aDolibarr gives no tax advice: which treatment a gift card has is decided by the
shop and its accountant, and aDolibarr only books it. Search the code for the entry id to find where a rule is used.

## LB-VOUCHER-SPV: single-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. b) and § 9a ods. 2
- **Summary:** a single-purpose voucher is one where the place of supply and the tax due are known when it is issued.
  Each transfer of it, the sale included, is the supply itself, so handing over the goods or services for it is not
  taxed again.
- **EU basis:** Council Directive 2006/112/EC as amended by Council Directive (EU) 2016/1065. **unverified:** the
  articles of the directive.
- **Version relied on:** text in force on 2026-01-01
- **Checked:** **unverified** for aDolibarr. The summary follows the entry of the same id in aVoucher's legal basis, which
  quotes the act as read on 2026-12-22; it was not read again here.
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `Orders\OrderLineBuilder::voucherUseLines()`; [Order export](export.md#gift-cards-used-to-pay)

## LB-VOUCHER-MPV: multi-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. c) and § 9a ods. 5
- **Summary:** any voucher other than a single-purpose one. Its transfers before the goods or services are handed over
  are not taxed; the supply is taxed when the voucher is redeemed.
- **EU basis:** as LB-VOUCHER-SPV (**unverified**).
- **Version relied on:** text in force on 2026-01-01
- **Checked:** **unverified** for aDolibarr, as LB-VOUCHER-SPV.
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `Orders\OrderLineBuilder::voucherLine()` (sold at 0 %); [Order export](export.md#gift-cards-sold)

## LB-DISCOUNT-BASE: a discount lowers the taxable amount

- **Jurisdiction:** EU
- **Act:** Council Directive 2006/112/EC, Article 79, point (b)
- **Summary:** price discounts and rebates granted to the customer and obtained at the time of the supply are not part of
  the taxable amount. aDolibarr treats the use of a promotional gift card, for which nothing was paid, as such a discount.
- **Version relied on:** none: the text was not read.
- **Checked:** **unverified**. Neither the article nor its national counterpart was read, nor whether it covers a
  promotional card; ask your accountant.
- **Source:** https://eur-lex.europa.eu/eli/dir/2006/112/oj (not read)
- **Used in:** `Orders\OrderLineBuilder::voucherUseLines()`; [Order export](export.md#gift-cards-used-to-pay)
