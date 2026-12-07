import { useEffect, useRef, useState } from "react"
import { Button } from "@/components/fabricui/button"
import { InputGroup, InputGroupInput } from "@/components/fabricui/input"

type PageInfo = { page: number; pages: number; total: number }

/**
 * 卡密列表的搜索与翻页：Fabric Kit 的 InputGroup + Button。
 * 列表仍由 admin.js 渲染，这里通过自定义事件双向通信：
 *   → fk:cards-filter { query }   输入搜索词
 *   → fk:cards-page   { page }    跳页
 *   ← fk:cards-pageinfo { page, pages, total }  列表回传分页状态
 */
export function CardListControls() {
  const [query, setQuery] = useState("")
  const [page, setPage] = useState(1)
  const [pages, setPages] = useState(1)
  const [total, setTotal] = useState(0)
  const firstRun = useRef(true)

  useEffect(() => {
    const onInfo = (event: Event) => {
      const detail = (event as CustomEvent<PageInfo>).detail
      if (!detail) return
      setPage(detail.page)
      setPages(detail.pages)
      setTotal(detail.total)
    }
    window.addEventListener("fk:cards-pageinfo", onInfo as EventListener)
    return () => window.removeEventListener("fk:cards-pageinfo", onInfo as EventListener)
  }, [])

  // 输入防抖：避免每敲一个字都重排列表
  useEffect(() => {
    if (firstRun.current) {
      firstRun.current = false
      return
    }
    const timer = setTimeout(() => {
      window.dispatchEvent(new CustomEvent("fk:cards-filter", { detail: { query } }))
    }, 180)
    return () => clearTimeout(timer)
  }, [query])

  const go = (next: number) => {
    if (next < 1 || next > pages || next === page) return
    window.dispatchEvent(new CustomEvent("fk:cards-page", { detail: { page: next } }))
  }

  return (
    <div className="cards-controls">
      <InputGroup className="cards-search">
        <svg className="icon" viewBox="0 0 24 24" aria-hidden="true">
          <circle cx="11" cy="11" r="7" />
          <path d="m16.5 16.5 4 4" />
        </svg>
        <InputGroupInput
          type="search"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="搜索卡密掩码、备注或编号"
          aria-label="搜索卡密"
        />
      </InputGroup>

      <div className="cards-pager" aria-label={"第 " + page + " 页，共 " + pages + " 页，" + total + " 张卡密"}>
        <Button
          variant="ghost"
          size="sm"
          onClick={() => go(page - 1)}
          disabled={page <= 1}
          aria-label="上一页"
        >
          <svg className="icon icon--sm" viewBox="0 0 24 24" aria-hidden="true">
            <path d="m14 6-6 6 6 6" />
          </svg>
        </Button>
        <span className="cards-pager__now">
          {page} / {pages}
        </span>
        <Button
          variant="ghost"
          size="sm"
          onClick={() => go(page + 1)}
          disabled={page >= pages}
          aria-label="下一页"
        >
          <svg className="icon icon--sm" viewBox="0 0 24 24" aria-hidden="true">
            <path d="m10 6 6 6-6 6" />
          </svg>
        </Button>
      </div>
    </div>
  )
}
