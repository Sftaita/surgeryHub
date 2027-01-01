import * as Sentry from "@sentry/react";
import ReactDOM from "react-dom/client";
import { createBrowserRouter, RouterProvider } from "react-router-dom";
import App from "./app/App";
import { AppProviders } from "./app/providers/AppProviders";
import { installStaleBundleRecovery } from "./app/features/app-version/staleBundleRecovery";

Sentry.init({
  dsn: import.meta.env.VITE_SENTRY_DSN,
  enabled: !!import.meta.env.VITE_SENTRY_DSN,
  environment: import.meta.env.MODE,
  integrations: [Sentry.browserTracingIntegration()],
  tracesSampleRate: 0.1,
  sendDefaultPii: true,
});

// D-163 — chunk d'un ancien bundle introuvable après un déploiement : un rechargement.
installStaleBundleRecovery();

// A data router, required by `useBlocker` (unsaved changes); the routes stay declared in AppRouter.
const router = createBrowserRouter([{ path: "*", element: <AppProviders><App /></AppProviders> }]);

ReactDOM.createRoot(document.getElementById("root")!).render(<RouterProvider router={router} />);
