import SwiftUI
import WebKit

@main
struct CampoApp: App {
    @StateObject private var web = CampoWeb()

    var body: some Scene {
        WindowGroup {
            TabView {
                CampoBrowser(web: web)
                    .tabItem { Label("Campo", systemImage: "leaf") }
                AgendaView(web: web)
                    .tabItem { Label("Agenda", systemImage: "calendar") }
            }
            .tint(Color("CampoGreen"))
        }
    }
}

struct CampoBrowser: View {
    @ObservedObject var web: CampoWeb

    var body: some View {
        NavigationStack {
            WebPage(web: web)
                .overlay {
                    if web.failed {
                        ContentUnavailableView {
                            Label("No se pudo abrir Campo", systemImage: "wifi.exclamationmark")
                        } description: {
                            Text("Revisá tu conexión a Internet.")
                        } actions: {
                            Button("Reintentar") { web.reload() }.buttonStyle(.borderedProminent)
                        }
                        .background(Color(uiColor: .systemBackground))
                    } else if web.loading {
                        ProgressView().padding().background(.regularMaterial, in: Capsule())
                    }
                }
                .toolbar {
                    ToolbarItem(placement: .topBarTrailing) {
                        Button("Recargar", systemImage: "arrow.clockwise") { web.reload() }
                    }
                }
                .navigationTitle("Campo")
                .navigationBarTitleDisplayMode(.inline)
        }
        .sheet(item: $web.file) { file in
            ShareFile(url: file.url)
        }
        .alert("Descarga", isPresented: $web.downloadFailed) {
            Button("Aceptar", role: .cancel) {}
        } message: {
            Text("No se pudo descargar el informe. Volvé a intentarlo.")
        }
    }
}

struct WebPage: UIViewRepresentable {
    let web: CampoWeb

    func makeUIView(context: Context) -> WKWebView { web.page }
    func updateUIView(_ view: WKWebView, context: Context) {}
}

struct ShareFile: UIViewControllerRepresentable {
    let url: URL

    func makeUIViewController(context: Context) -> UIActivityViewController {
        UIActivityViewController(activityItems: [url], applicationActivities: nil)
    }

    func updateUIViewController(_ controller: UIActivityViewController, context: Context) {}
}
