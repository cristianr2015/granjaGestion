import Foundation
import Combine
import UIKit
import WebKit

struct ReportFile: Identifiable {
    let id = UUID()
    let url: URL
}

@MainActor
private final class NavigationBridge: NSObject, WKScriptMessageHandler {
    weak var web: CampoWeb?

    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        guard message.frameInfo.isMainFrame,
              message.frameInfo.securityOrigin.host == CampoWeb.origin.host,
              let data = message.body as? [String: String] else { return }
        web?.account = data["account"] ?? ""
        web?.section = data["section"] ?? ""
        web?.admin = data["admin"] == "yes"
        web?.dialogOpen = data["dialog"] == "yes"
        web?.needsLogin = data["login"] == "yes"
    }
}

@MainActor
final class CampoWeb: NSObject, ObservableObject, WKNavigationDelegate, WKDownloadDelegate {
    nonisolated static let origin = URL(string: "https://campo.neoprintcardales.com.ar/")!
    let page: WKWebView
    @Published var account = ""
    @Published var section = ""
    @Published var admin = false
    @Published var dialogOpen = false
    @Published var needsLogin = false
    @Published var faceUser = FaceVault.user
    @Published var loginMessage = ""
    @Published var failed = false
    @Published var loading = true
    @Published var downloadFailed = false
    @Published var file: ReportFile? {
        didSet {
            if let oldValue { try? FileManager.default.removeItem(at: oldValue.url.deletingLastPathComponent()) }
        }
    }
    private var downloads: [ObjectIdentifier: URL] = [:]

    override init() {
        let config = WKWebViewConfiguration()
        config.websiteDataStore = .default()
        let bridge = NavigationBridge()
        config.userContentController.add(bridge, name: "campo")
        config.userContentController.addUserScript(WKUserScript(
            source: Self.mobileLayout, injectionTime: .atDocumentEnd, forMainFrameOnly: true))
        page = WKWebView(frame: .zero, configuration: config)
        super.init()
        bridge.web = self
        page.navigationDelegate = self
        page.allowsBackForwardNavigationGestures = true
        page.load(URLRequest(url: Self.origin))
    }

    private static let mobileLayout = """
    (() => {
        const workspace = document.querySelector('#workspace');
        const sidebar = document.querySelector('.sidebar');
        if (!workspace || !sidebar) return;
        const style = document.createElement('style');
        style.textContent = `
            .workspace { display: block; min-height: 0; }
            #workspace > .sidebar { display: none !important; }
            .main { padding: 20px 16px 28px; }
            .page-heading { gap: 12px; margin-bottom: 18px; }
            h1 { font-size: 1.86rem; letter-spacing: -.04em; }
            .metric, .panel, .sale-card, .lot-card, .raffle-card { border-radius: 18px; }
            .metrics, .charts, .alert-grid, .lot-grid { gap: 12px; }
            .primary, .secondary, .close { min-height: 44px; border-radius: 12px; }
            input, select, textarea { font-size: 16px; }
            .login { min-height: 100dvh; padding: 20px; }
            .login-card .brand { display: none; }
            .login-card h1 { margin: 0; font-size: 1.75rem; }
            .login-card { border-radius: 24px; }
            dialog { max-height: 90dvh; }
            @media (max-width: 380px) { .metrics { grid-template-columns: minmax(0, 1fr); } }
        `;
        document.head.append(style);
        const update = () => {
            const active = sidebar.querySelector('[aria-current="page"]');
            window.webkit.messageHandlers.campo.postMessage({
                account: workspace.hidden ? '' : sidebar.querySelector('#account-name').textContent,
                login: document.querySelector('#login').hidden ? 'no' : 'yes',
                section: workspace.hidden ? '' : active?.dataset.view || 'dashboard',
                dialog: document.querySelector('dialog[open]') ? 'yes' : 'no',
                admin: workspace.hidden || sidebar.querySelector('#users-nav').hidden ? 'no' : 'yes'
            });
        };
        const observer = new MutationObserver(update);
        observer.observe(workspace, {attributes: true, attributeFilter: ['hidden']});
        observer.observe(document.querySelector('#login'), {attributes: true, attributeFilter: ['hidden']});
        document.querySelectorAll('dialog').forEach(dialog =>
            observer.observe(dialog, {attributes: true, attributeFilter: ['open']}));
        observer.observe(sidebar, {subtree: true, attributes: true, childList: true,
            attributeFilter: ['hidden', 'aria-current']});
        update();
    })();
    """

    func navigate(_ key: String) {
        guard !account.isEmpty else { return }
        let selector = ["logout", "change-password"].contains(key) ? "#\(key)" : "[data-view='\(key)']"
        page.callAsyncJavaScript("""
            const button = document.querySelector(selector);
            if (!button || button.hidden || document.querySelector('dialog[open]')) return;
            button.click();
            if (button.dataset.view) window.scrollTo(0, 0);
            """, arguments: ["selector": selector], in: nil, in: .page, completionHandler: nil)
    }

    func reload() {
        failed = false
        loading = true
        if page.url == nil { page.load(URLRequest(url: Self.origin)) }
        else { page.reload() }
    }

    func webView(_ webView: WKWebView, decidePolicyFor action: WKNavigationAction,
                 decisionHandler: @escaping (WKNavigationActionPolicy) -> Void) {
        guard let url = action.request.url, url.scheme == "https" else {
            decisionHandler(.cancel)
            return
        }
        guard url.host == Self.origin.host, url.port == nil || url.port == 443 else {
            if action.navigationType == .linkActivated { UIApplication.shared.open(url) }
            decisionHandler(.cancel)
            return
        }
        decisionHandler(action.shouldPerformDownload ? .download : .allow)
    }

    func webView(_ webView: WKWebView, decidePolicyFor response: WKNavigationResponse,
                 decisionHandler: @escaping (WKNavigationResponsePolicy) -> Void) {
        let http = response.response as? HTTPURLResponse
        if let code = http?.statusCode, code >= 400 {
            failed = true
            loading = false
            decisionHandler(.cancel)
            return
        }
        let disposition = http?.value(forHTTPHeaderField: "Content-Disposition")?.lowercased()
        decisionHandler(disposition?.hasPrefix("attachment") == true ? .download : .allow)
    }

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        loading = false
        failed = false
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        showError(error)
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) {
        showError(error)
    }

    private func showError(_ error: Error) {
        guard (error as NSError).code != NSURLErrorCancelled else { return }
        loading = false
        failed = true
    }

    func webView(_ webView: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ webView: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) {
        download.delegate = self
    }

    func download(_ download: WKDownload, decideDestinationUsing response: URLResponse,
                  suggestedFilename: String, completionHandler: @escaping (URL?) -> Void) {
        let directory = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        do {
            try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: false)
            let name = (suggestedFilename as NSString).lastPathComponent
            let url = directory.appendingPathComponent(name.hasSuffix(".csv") ? name : "aportes.csv")
            downloads[ObjectIdentifier(download)] = url
            completionHandler(url)
        } catch {
            downloadFailed = true
            completionHandler(nil)
        }
    }

    func downloadDidFinish(_ download: WKDownload) {
        if let url = downloads.removeValue(forKey: ObjectIdentifier(download)) { file = ReportFile(url: url) }
    }

    func download(_ download: WKDownload, didFailWithError error: Error, resumeData: Data?) {
        if let url = downloads.removeValue(forKey: ObjectIdentifier(download)) {
            try? FileManager.default.removeItem(at: url.deletingLastPathComponent())
        }
        downloadFailed = true
    }
}
