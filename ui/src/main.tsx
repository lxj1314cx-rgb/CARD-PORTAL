import { createRoot } from "react-dom/client"
import "./index.css"
import "./island.css"
import { TicketSheet } from "./fabric-sheet"

const host = document.getElementById("fabric-ui-root")
if (host) {
  createRoot(host).render(<TicketSheet />)
}
