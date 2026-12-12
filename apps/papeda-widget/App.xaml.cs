using System;
using System.Linq;
using System.Threading;
using System.Windows;

namespace PapedaWidget
{
    public partial class App : Application
    {
        private const string DefaultUrl = "https://papeda.pta-papuabarat.go.id/todo-list/desktop?widget=1";
        private Mutex instance;

        protected override void OnStartup(StartupEventArgs args)
        {
            base.OnStartup(args);
            var testUrl = args.Args.FirstOrDefault(value => value.StartsWith("--test-url=", StringComparison.Ordinal));
            var testMode = testUrl != null;
            var startUrl = new Uri(DefaultUrl);
            if (testMode)
            {
                if (!Uri.TryCreate(testUrl.Substring("--test-url=".Length), UriKind.Absolute, out startUrl)
                    || !startUrl.IsLoopback || startUrl.Scheme != Uri.UriSchemeHttp)
                {
                    MessageBox.Show("Gunakan URL HTTP lokal untuk menguji widget.", "Widget Matriks PAPEDA");
                    Shutdown(1);
                    return;
                }
            }

            instance = new Mutex(true, testMode ? @"Local\PapedaMatriksWidget.Test" : @"Local\PapedaMatriksWidget",
                out var firstInstance);
            if (!firstInstance)
            {
                Shutdown();
                return;
            }

            MainWindow = new MatrixWindow(startUrl, args.Args.Contains("--startup"), testMode);
            MainWindow.Show();
        }

        protected override void OnExit(ExitEventArgs args)
        {
            instance?.Dispose();
            base.OnExit(args);
        }
    }
}
