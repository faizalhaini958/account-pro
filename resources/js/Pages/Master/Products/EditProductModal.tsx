import { useState } from "react"
import { router, useForm } from "@inertiajs/react"
import { useTranslation } from "react-i18next"
import { Button } from "@/Components/ui/button"
import { Checkbox } from "@/Components/ui/checkbox"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog"
import { Input } from "@/Components/ui/input"
import { Label } from "@/Components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/Components/ui/select"
import { Textarea } from "@/Components/ui/textarea"
import type { Product } from "./columns"

type Category = { id: number; name: string }

export function EditProductModal({ product, categories, onClose }: { product: Product; categories: Category[]; onClose: () => void }) {
    const { t } = useTranslation()
    const [adjustQty, setAdjustQty] = useState("")
    const [adjustReason, setAdjustReason] = useState("")
    const [adjusting, setAdjusting] = useState(false)
    const [adjustError, setAdjustError] = useState("")
    const { data, setData, put, processing, errors } = useForm({
        name: product.name,
        sku: product.sku ?? "",
        type: product.type,
        retail_price: String(product.retail_price),
        purchase_cost: String(product.purchase_cost),
        description: product.description ?? "",
        product_category_id: product.category_id?.toString() ?? "",
        track_inventory: Boolean(product.track_inventory),
        is_active: Boolean(product.is_active),
    })

    const adjustStock = () => {
        setAdjustError("")
        setAdjusting(true)
        router.post(route("master.products.adjust-stock", product.id), {
            quantity: Number(adjustQty),
            reason: adjustReason.trim(),
        }, {
            preserveScroll: true,
            onSuccess: () => { setAdjustQty(""); setAdjustReason("") },
            onError: (newErrors) => setAdjustError(Object.values(newErrors)[0] || t("common.error", "Unable to adjust stock")),
            onFinish: () => setAdjusting(false),
        })
    }

    return (
        <Dialog open onOpenChange={(open) => { if (!open) onClose() }}>
            <DialogContent className="flex max-h-[90vh] max-w-2xl flex-col gap-0 overflow-hidden p-0">
                <DialogHeader className="shrink-0 px-6 pb-4 pt-6 pr-12">
                    <DialogTitle>{t("products.editTitle", "Edit Product")}: {product.name}</DialogTitle>
                    <DialogDescription>{t("products.details", "Product Details")}</DialogDescription>
                </DialogHeader>
                <form className="flex min-h-0 flex-1 flex-col overflow-hidden" onSubmit={(event) => {
                    event.preventDefault()
                    put(route("master.products.update", product.id), { onSuccess: onClose })
                }}>
                    <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-4">
                        <div className="space-y-2">
                            <Label htmlFor="edit-product-name">{t("products.name")} *</Label>
                            <Input id="edit-product-name" value={data.name} onChange={(event) => setData("name", event.target.value)} required />
                            {errors.name && <p className="text-sm text-destructive">{errors.name}</p>}
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="edit-product-sku">{t("products.sku")}</Label>
                                <Input id="edit-product-sku" value={data.sku} onChange={(event) => setData("sku", event.target.value)} />
                                {errors.sku && <p className="text-sm text-destructive">{errors.sku}</p>}
                            </div>
                            <div className="space-y-2">
                                <Label>{t("products.type")}</Label>
                                <Select value={data.type} onValueChange={(value: "product" | "service") => setData("type", value)}>
                                    <SelectTrigger><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="product">{t("products.type.product")}</SelectItem>
                                        <SelectItem value="service">{t("products.type.service")}</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        <div className="space-y-2">
                            <Label>{t("products.category")}</Label>
                            <Select value={data.product_category_id || "none"} onValueChange={(value) => setData("product_category_id", value === "none" ? "" : value)}>
                                <SelectTrigger><SelectValue placeholder={t("products.selectCategory")} /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">{t("inventoryValuation.uncategorized", "Uncategorized")}</SelectItem>
                                    {categories.map((category) => <SelectItem key={category.id} value={String(category.id)}>{category.name}</SelectItem>)}
                                </SelectContent>
                            </Select>
                            {errors.product_category_id && <p className="text-sm text-destructive">{errors.product_category_id}</p>}
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="edit-retail-price">{t("products.retailPrice")} *</Label>
                                <Input id="edit-retail-price" type="number" min="0" step="0.01" value={data.retail_price} onChange={(event) => setData("retail_price", event.target.value)} required />
                                {errors.retail_price && <p className="text-sm text-destructive">{errors.retail_price}</p>}
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="edit-purchase-cost">{t("products.purchaseCost")} *</Label>
                                <Input id="edit-purchase-cost" type="number" min="0" step="0.01" value={data.purchase_cost} onChange={(event) => setData("purchase_cost", event.target.value)} required />
                                {errors.purchase_cost && <p className="text-sm text-destructive">{errors.purchase_cost}</p>}
                            </div>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="edit-product-description">{t("products.description")}</Label>
                            <Textarea id="edit-product-description" value={data.description} onChange={(event) => setData("description", event.target.value)} rows={2} />
                        </div>
                        {data.type === "product" && <div className="flex items-center gap-2">
                            <Checkbox id="edit-track-inventory" checked={data.track_inventory} onCheckedChange={(checked) => setData("track_inventory", checked === true)} />
                            <Label htmlFor="edit-track-inventory">{t("products.trackInventory")}</Label>
                        </div>}
                        {data.type === "product" && data.track_inventory && <div className="space-y-3 rounded-md border p-4">
                            <div className="flex justify-between"><Label>{t("products.currentStock")}</Label><span className="font-semibold">{Number(product.current_stock)}</span></div>
                            <p className="text-xs text-muted-foreground">Laraskan stok dengan sebab; pelarasan direkod dalam lejar. (Adjust stock with a reason; the adjustment is posted to the ledger.)</p>
                            <div className="grid grid-cols-3 gap-2">
                                <Input type="number" step="any" placeholder="+/- qty" value={adjustQty} onChange={(event) => setAdjustQty(event.target.value)} />
                                <Input className="col-span-2" placeholder="Reason / Sebab" value={adjustReason} onChange={(event) => setAdjustReason(event.target.value)} />
                            </div>
                            <Button type="button" variant="outline" disabled={adjusting || !adjustQty || Number(adjustQty) === 0 || !adjustReason.trim()} onClick={adjustStock}>Laras stok / Adjust stock</Button>
                            {adjustError && <p className="text-sm text-destructive">{adjustError}</p>}
                        </div>}
                        <div className="flex items-center gap-2">
                            <Checkbox id="edit-product-active" checked={data.is_active} onCheckedChange={(checked) => setData("is_active", checked === true)} />
                            <Label htmlFor="edit-product-active">{t("master.isActive")}</Label>
                        </div>
                    </div>
                    <DialogFooter className="shrink-0 border-t px-6 py-4">
                        <Button type="button" variant="outline" onClick={onClose}>{t("master.cancel")}</Button>
                        <Button type="submit" disabled={processing}>{t("common.saveChanges")}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    )
}
