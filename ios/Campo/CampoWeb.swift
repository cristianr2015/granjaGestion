import Foundation
import Combine
import UIKit
import WebKit

struct ReportFile: Identifiable {
    let id = UUID()
    let url: URL
}

@MainActor
final class CampoWeb: NSObject, ObservableObject, WKNavigationDelegate, WKDownloadDelegate {
    nonisolated static let origin = URL(string: "https://campo.neoprintcardales.com.ar/")!
    let page: WKWebView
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
        page = WKWebView(frame: .zero, configuration: config)
        super.init()
        page.navigationDelegate = self
        page.allowsBackForwardNavigationGestures = true
        page.load(URLRequest(url: Self.origin))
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
