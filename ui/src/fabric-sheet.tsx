import { useEffect, useRef, useState } from "react"
import { Sheet } from "@/components/fabricui/sheet"
import { Button } from "@/components/fabricui/button"
import { Badge } from "@/components/fabricui/badge"
import { Field, FieldHint, FieldLabel, Input } from "@/components/fabricui/input"
import { Textarea } from "@/components/fabricui/textarea"

type Delivery = {
  url?: string
  note?: string
  files?: { id: number; name: string; size: number }[]
  delivered_text?: string
}

export type Ticket = {
  id: string
  site_name: string
  site_url: string
  card_mask: string
  created_text: string
  status: string
  delivery?: Delivery | null
}

type OpenDetail = { ticket: Ticket; trigger?: HTMLElement }

function csrfToken(): string {
  const meta = document.querySelector('meta[name="csrf-token"]')
  return meta?.getAttribute("content") || ""
}

/**
 * 工单详情：使用 Fabric Kit 官方 Sheet（布料拉入 + 焦点锁定 + Escape/遮罩关闭）。
 * 与 PHP 的交互保持原样：POST 到 action.php 的 op=deliver。
 */
export function TicketSheet() {
  const [open, setOpen] = useState(false)
  const [ticket, setTicket] = useState<Ticket | null>(null)
  const [url, setUrl] = useState("")
  const [note, setNote] = useState("")
  const [error, setError] = useState("")
  const [saving, setSaving] = useState(false)

  const fileRef = useRef<HTMLInputElement>(null)
  const triggerRef = useRef<HTMLElement | null>(null)

  useEffect(() => {
    const onOpen = (event: Event) => {
      const detail = (event as CustomEvent<OpenDetail>).detail
      if (!detail?.ticket) return
      triggerRef.current = detail.trigger ?? null
      setTicket(detail.ticket)
      setUrl(detail.ticket.delivery?.url || "")
      setNote(detail.ticket.delivery?.note || "")
      setError("")
      setSaving(false)
      if (fileRef.current) fileRef.current.value = ""
      setOpen(true)
    }
    window.addEventListener("fk:open-ticket", onOpen as EventListener)
    return () => window.removeEventListener("fk:open-ticket", onOpen as EventListener)
  }, [])

  const handleOpenChange = (next: boolean) => {
    setOpen(next)
    if (!next) {
      const el = triggerRef.current
      triggerRef.current = null
      if (el && el.isConnected) requestAnimationFrame(() => el.focus({ preventScroll: true }))
    }
  }

  const submit = async () => {
    if (!ticket || saving) return
    setSaving(true)
    setError("")

    const form = new FormData()
    form.append("op", "deliver")
    form.append("csrf_token", csrfToken())
    form.append("ticket_id", ticket.id)
    form.append("delivery_url", url.trim())
    form.append("note", note.trim())
    const picked = fileRef.current?.files
    if (picked) {
      for (const file of Array.from(picked)) form.append("files[]", file)
    }

    try {
      const res = await fetch("action.php", {
        method: "POST",
        body: form,
        credentials: "same-origin",
        headers: { "X-Requested-With": "fetch" },
      })
      const json = await res.json().catch(() => null)
      if (!json || !json.ok) {
        throw new Error((json && json.msg) || "下发失败，请稍后重试")
      }
      window.dispatchEvent(new CustomEvent("fk:delivered", { detail: ticket }))
      setOpen(false)
    } catch (err) {
      setError(err instanceof Error ? err.message : "下发失败，请稍后重试")
    } finally {
      setSaving(false)
    }
  }

  const delivery = ticket?.delivery
  const files = delivery?.files ?? []

  return (
    <Sheet
      trigger={<span hidden />}
      open={open}
      onOpenChange={handleOpenChange}
      title="任务详情"
      description={ticket ? `${ticket.id} · 归属卡密 ${ticket.card_mask}` : undefined}
      footer={
        <>
          <Button variant="ghost" data-close="cancel">
            取消
          </Button>
          <Button variant="primary" onClick={submit} disabled={saving}>
            {saving ? "下发中…" : "确认下发"}
          </Button>
        </>
      }
    >
      {ticket && (
        <>
          <div className="detail-facts">
            <div>
              <span>网站名称</span>
              <b>{ticket.site_name}</b>
            </div>
            <div>
              <span>提交链接</span>
              <a href={ticket.site_url} target="_blank" rel="noopener noreferrer">
                {ticket.site_url}
              </a>
            </div>
            <div>
              <span>提交时间</span>
              <b>{ticket.created_text}</b>
            </div>
            <div>
              <span>状态</span>
              <Badge variant={ticket.status === "done" ? "success" : "default"} dot>
                {ticket.status === "done" ? "已下发" : "待处理"}
              </Badge>
            </div>
          </div>

          {delivery && (delivery.url || delivery.note || files.length > 0) && (
            <div className="detail-delivered">
              <span className="detail-delivered__head">上次下发</span>
              {delivery.url && (
                <a href={delivery.url} target="_blank" rel="noopener noreferrer">
                  {delivery.url}
                </a>
              )}
              {files.length > 0 && (
                <span>
                  {files.length} 个文件：{files.map((f) => f.name).join("、")}
                </span>
              )}
              {delivery.note && <span>备注：{delivery.note}</span>}
              {delivery.delivered_text && <span>时间：{delivery.delivered_text}</span>}
            </div>
          )}

          <Field as="div">
            <FieldLabel htmlFor="fk-delivery-url">下发链接</FieldLabel>
            <Input
              id="fk-delivery-url"
              type="url"
              name="delivery_url"
              placeholder="https://..."
              value={url}
              onChange={(e) => setUrl(e.target.value)}
            />
            <FieldHint>留空表示只下发备注或文件。</FieldHint>
          </Field>

          <Field as="div">
            <FieldLabel htmlFor="fk-delivery-note">管理员备注</FieldLabel>
            <Textarea
              id="fk-delivery-note"
              name="note"
              placeholder="给用户的说明"
              maxLength={500}
              autoGrow
              value={note}
              onChange={(e) => setNote(e.target.value)}
            />
          </Field>

          <Field as="div">
            <FieldLabel htmlFor="fk-delivery-files">下发文件</FieldLabel>
            <input id="fk-delivery-files" ref={fileRef} className="detail-file" type="file" name="files[]" multiple />
            <FieldHint>可多选，单个不超过 50MB，合计不超过 100MB。</FieldHint>
          </Field>

          {error && (
            <p className="detail-error" role="alert">
              {error}
            </p>
          )}
        </>
      )}
    </Sheet>
  )
}
