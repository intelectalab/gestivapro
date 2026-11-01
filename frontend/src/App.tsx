import { BrowserRouter, Route, Routes } from 'react-router'
import { AppearanceProvider } from './components/AppearanceProvider'
import { ComponentsPage } from './pages/ComponentsPage'
import { HomePage } from './pages/HomePage'
import { PendingPage } from './pages/PendingPage'

export default function App() {
  return (
    <AppearanceProvider>
      <BrowserRouter>
        <Routes>
          <Route path="/" element={<HomePage />} />
          <Route path="/componentes" element={<ComponentsPage />} />
          <Route path="*" element={<PendingPage />} />
        </Routes>
      </BrowserRouter>
    </AppearanceProvider>
  )
}
